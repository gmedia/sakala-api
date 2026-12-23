<?php

declare(strict_types=1);

use App\Actions\Abuse\CloseAbuseReportAction;
use App\Actions\Abuse\SuspendScanningProjectAction;
use App\Actions\Abuse\TriageAbuseReportAction;
use App\Actions\Admin\UnsuspendProjectAction;
use App\Data\Abuse\TriageAbuseReportData;
use App\Data\Admin\ProjectControlData;
use App\Enums\AbuseReportCategory;
use App\Enums\AbuseReportEventType;
use App\Enums\AbuseReportSeverity;
use App\Enums\AbuseReportSource;
use App\Enums\AbuseReportStatus;
use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\DeploymentStatus;
use App\Enums\ProjectStatus;
use App\Models\AbuseReport;
use App\Models\AgentCommand;
use App\Models\AgentNode;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\ProjectControlRequest;
use App\Models\WorkloadEgressMinute;
use App\Notifications\Project\ProjectSuspendedNotification;
use App\Notifications\UserAlertNotification;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-25T09:00:00Z'));
    enableEgressDetector();
    Notification::fake();
    $this->node = idleSleepNode();
    [$this->project] = idleSleepProject($this->node);
    $this->admin = adminApiAdmin();
});

/** Finishes the open commands of the suspension, as the node would. */
function finishSuspension(Project $project): void
{
    AgentCommand::query()->where('project_id', $project->id)->open()->update(['status' => AgentCommandStatus::Succeeded]);
}

function liftSuspension(Project $project): void
{
    finishSuspension($project);
    app(UnsuspendProjectAction::class)->handle($project, test()->admin, new ProjectControlData('Sudah diperiksa.', null));
}

test('a minute is stored once per project, summed over its containers, and not kept in the node', function (): void {
    $report = egressReport([
        egressItem($this->project, egressCounts(600, 2, 2, 2, [5432 => 560, 'udp/53' => 40])),
        egressItem($this->project, egressCounts(90, 30, 30, 1, [22 => 90]), replica: 1),
    ], minute: ['observed_seconds' => 58, 'lost_events' => null]);

    sendEgress($this->node, $report)->assertOk();
    sendEgress($this->node, $report)->assertOk();

    expect(WorkloadEgressMinute::query()->sole())
        ->project_id->toBe($this->project->id)
        ->agent_node_id->toBe($this->node->id)
        ->observed_seconds->toBe(58)
        ->lost_events->toBeNull()
        ->containers->toBe(2)
        ->new_conns->toBe(690)
        ->distinct_dst_ips->toBe(32)
        ->distinct_dst_pairs->toBe(32)
        ->distinct_dst_ports->toBe(3)
        ->off_web_pairs->toBe(30)
        ->top_dst_ports->toEqual([['protocol' => 'tcp', 'port' => 5432, 'new_conns' => 560], ['protocol' => 'tcp', 'port' => 22, 'new_conns' => 90], ['protocol' => 'udp', 'port' => 53, 'new_conns' => 40]])
        ->and(json_encode($this->node->fresh()->metadata))->not->toContain('egress')
        ->and(AbuseReport::query()->exists())->toBeFalse();
});

test('the agent\'s own example is understood', function (): void {
    [$scanner] = idleSleepProject($this->node, ['id' => 'ff66ed4a-6303-4be6-8ef4-63c28b112680']);
    $this->travelTo(CarbonImmutable::parse('2026-12-25T09:15:04Z'));

    $this->withHeaders(idleSleepHeaders($this->node))->postJson('/api/agent/v1/heartbeat', agentHeartbeatFixture('workload-egress'))->assertOk();

    // The other two items are projects this node does not have.
    expect(WorkloadEgressMinute::query()->sole())
        ->project_id->toBe($scanner->id)
        ->new_conns->toBe(6120)
        ->distinct_capped->toBeTrue()
        ->off_web_pairs->toBeGreaterThan(2000)
        ->and(AbuseReport::query()->sole())
        ->severity->toBe(AbuseReportSeverity::Medium)
        ->category->toBe(AbuseReportCategory::Scanning);
});

test('with a flag off nothing is stored, and the counts stay out of the node', function (string $flag): void {
    config([$flag => false]);

    sendEgressMinutes($this->node, $this->project, scanCounts(), 3);

    expect(WorkloadEgressMinute::query()->exists())->toBeFalse()
        ->and(AbuseReport::query()->exists())->toBeFalse()
        ->and(json_encode($this->node->fresh()->metadata))->not->toContain('egress');
})->with(['sakala.abuse_detectors.egress.enabled', 'sakala.abuse_reports.enabled']);

test('a report that cannot be read costs the node nothing else', function (mixed $report): void {
    Log::spy();

    sendEgress($this->node, $report instanceof Closure ? $report() : $report)->assertOk();

    expect(WorkloadEgressMinute::query()->exists())->toBeFalse()
        ->and($this->node->fresh()->last_seen_at)->not->toBeNull()
        ->and(json_encode($this->node->fresh()->metadata))->not->toContain('egress');
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'abuse.egress_dropped' && $context['whole_report']);
})->with([
    'a string' => ['rusak'],
    'a list' => [[1, 2]],
    'no items' => [['last_minute' => []]],
    'a word for a time' => [fn () => egressReport([], minute: ['ended_at' => 'now'])],
    'an impossible time' => [fn () => egressReport([], minute: ['ended_at' => '2026-13-45T99:00:00Z'])],
    'a minute of ten minutes' => [fn () => egressReport([], minute: ['started_at' => now()->subMinutes(10)->toIso8601ZuluString()])],
    'a minute that ends before it starts' => [fn () => egressReport([], minute: ['started_at' => now()->addMinute()->toIso8601ZuluString()])],
    'too old' => [fn () => egressReport([], CarbonImmutable::now()->subMinutes(11))],
    'in the future' => [fn () => egressReport([], CarbonImmutable::now()->addMinute())],
    'negative seconds' => [fn () => egressReport([], minute: ['observed_seconds' => -1])],
]);

test('a broken item is left out and the others count', function (): void {
    sendEgress($this->node, egressReport([
        'x',
        ['project_id' => 'bukan-uuid', 'last_minute' => scanCounts()],
        ['project_id' => [$this->project->id], 'last_minute' => scanCounts()],
        egressItem($this->project, [...scanCounts(), 'distinct_dst_pairs' => 'banyak']),
        egressItem($this->project, egressCounts(70, 1, 1, 1, [443 => 70])),
    ]))->assertOk();

    expect(WorkloadEgressMinute::query()->sole()->new_conns)->toBe(70);
});

test('a node cannot speak for a project it does not run, also not one it once had or has not started', function (DeploymentStatus $status): void {
    enableEgressDetector(suspends: true);
    [$elsewhere] = idleSleepProject(AgentNode::factory()->create(), deploymentOverrides: ['sequence' => 2]);
    Deployment::factory()->for($elsewhere)->create(['agent_node_id' => $this->node->id, 'status' => $status, 'sequence' => 1]);

    sendEgressMinutes($this->node, $elsewhere, scanCounts(), 3);

    expect(WorkloadEgressMinute::query()->exists())->toBeFalse()
        ->and($elsewhere->fresh()->status)->toBe(ProjectStatus::Active);
})->with([DeploymentStatus::Succeeded, DeploymentStatus::Failed, DeploymentStatus::Cancelled, DeploymentStatus::Queued]);

test('a node speaks for a project that is being deployed to it', function (): void {
    [$moving] = idleSleepProject(AgentNode::factory()->create());
    Deployment::factory()->for($moving)->create(['agent_node_id' => $this->node->id, 'status' => DeploymentStatus::Deploying, 'sequence' => 2]);

    sendEgressMinutes($this->node, $moving, scanCounts(), 1);

    expect(WorkloadEgressMinute::query()->sole()->project_id)->toBe($moving->id);
});

test('replicas that reach the same hosts are not a severe scan', function (): void {
    enableEgressDetector(suspends: true);
    $webhooks = egressCounts(150, 150, 150, 1, [8443 => 150]);

    foreach (range(1, 4) as $ignored) {
        $this->travel(1)->minutes();
        sendEgress($this->node, egressReport(array_map(fn (int $replica): array => egressItem($this->project, $webhooks, $replica), range(0, 3))))->assertOk();
    }

    expect($this->project->fresh()->status)->toBe(ProjectStatus::Active)
        ->and(AbuseReport::query()->sole()->severity)->toBe(AbuseReportSeverity::Medium);
});

test('a finding that gets worse, or suspends, is announced again after an admin took it', function (bool $suspends): void {
    enableEgressDetector(suspends: $suspends);
    sendEgressMinutes($this->node, $this->project, scanCounts(), 1);
    app(TriageAbuseReportAction::class)->handle($this->admin, AbuseReport::query()->sole(), new TriageAbuseReportData(null, null, null, null));
    sendEgressMinutes($this->node, $this->project, scanCounts(), 1);
    expect(AbuseReport::query()->urgentAndNew()->exists())->toBeFalse();

    sendEgressMinutes($this->node, $this->project, scanCounts(), 1);

    expect(AbuseReport::query()->urgentAndNew()->sole()->assigned_to)->toBe($this->admin->id)
        ->and($this->project->fresh()->status)->toBe($suspends ? ProjectStatus::Suspended : ProjectStatus::Active);
})->with([false, true]);

test('a suspension is announced also when the severe finding was already taken', function (): void {
    sendEgressMinutes($this->node, $this->project, scanCounts(), 3);
    app(TriageAbuseReportAction::class)->handle($this->admin, AbuseReport::query()->sole(), new TriageAbuseReportData(null, null, null, null));
    enableEgressDetector(suspends: true);

    sendEgressMinutes($this->node, $this->project, scanCounts(), 1);

    expect($this->project->fresh()->status)->toBe(ProjectStatus::Suspended)
        ->and(AbuseReport::query()->urgentAndNew()->exists())->toBeTrue();
});

test('a scan that goes on is one report, which gets worse and tells maintainers', function (): void {
    sendEgressMinutes($this->node, $this->project, scanCounts(), 1);
    $report = AbuseReport::query()->sole();
    expect($report)
        ->source->toBe(AbuseReportSource::DetectorEgress)
        ->category->toBe(AbuseReportCategory::Scanning)
        ->status->toBe(AbuseReportStatus::New)
        ->severity->toBe(AbuseReportSeverity::Medium)
        ->workspace_id->toBe($this->project->workspace_id);

    sendEgressMinutes($this->node, $this->project, scanCounts(500), 9);

    $report = AbuseReport::query()->sole();
    expect($report)
        ->severity->toBe(AbuseReportSeverity::High)
        ->occurrences->toBe(10)
        ->and($report->first_seen_at->equalTo('2026-12-25T09:00:00Z'))->toBeTrue()
        ->and($report->last_seen_at->equalTo('2026-12-25T09:10:00Z'))->toBeTrue()
        ->and($report->evidence)->toMatchArray(['rule' => 'scan_severe', 'severity' => 'high', 'thresholds' => ['off_web_pairs' => 300, 'minutes' => 3]])
        ->and($report->evidence['peak']['new_conns'])->toBe(600)
        ->and(array_column($report->evidence['minutes'], 'ended_at'))->toHaveCount(10)
        ->and($report->events()->orderBy('id')->pluck('type')->all())->toBe([AbuseReportEventType::Detected, AbuseReportEventType::Escalated])
        // Automatic suspension is off.
        ->and($this->project->fresh()->status)->toBe(ProjectStatus::Active);

    $this->artisan('platform:health', ['--json' => true])->expectsOutputToContain($report->reference);
    $this->actingAs($this->admin, 'web')->getJson(abuseReportUrl($report))
        ->assertOk()
        ->assertJsonPath('data.evidence.rule', 'scan_severe')
        ->assertJsonPath('data.evidence.top_dst_ports.0.protocol', 'tcp')
        ->assertJsonPath('data.events.0.type', 'detected');
});

test('a busy crawler is reported for people to judge, never as severe', function (): void {
    enableEgressDetector(suspends: true);

    sendEgressMinutes($this->node, $this->project, egressCounts(600, 551, 551, 3, [443 => 500, 80 => 50, 'udp/53' => 50]), 35);

    // Nor a second time as a proxy, though it fans out too.
    expect(AbuseReport::query()->sole()->severity)->toBe(AbuseReportSeverity::Medium)
        ->and($this->project->fresh()->status)->toBe(ProjectStatus::Active);
});

test('steady fan-out is a proxy suspicion', function (): void {
    sendEgressMinutes($this->node, $this->project, egressCounts(200, 60, 60, 1, [443 => 200]), 26);
    expect(AbuseReport::query()->exists())->toBeFalse();

    sendEgressMinutes($this->node, $this->project, egressCounts(200, 60, 60, 1, [443 => 200]), 6);
    expect(AbuseReport::query()->sole())->category->toBe(AbuseReportCategory::Proxy)->severity->toBe(AbuseReportSeverity::Low);
});

test('a dismissed finding stays quiet for a week unless it gets worse', function (): void {
    $suspect = egressCounts(250, 250, 250, 1, [443 => 250]);
    sendEgressMinutes($this->node, $this->project, $suspect, 2);
    app(CloseAbuseReportAction::class)->dismiss($this->admin, AbuseReport::query()->sole(), 'Crawler untuk tugas kuliah.');

    sendEgressMinutes($this->node, $this->project, $suspect, 5);
    expect(AbuseReport::query()->count())->toBe(1);

    sendEgressMinutes($this->node, $this->project, scanCounts(), 3);
    expect(AbuseReport::query()->open()->sole()->severity)->toBe(AbuseReportSeverity::High);
    app(CloseAbuseReportAction::class)->dismiss($this->admin, AbuseReport::query()->open()->sole(), 'Sudah dibicarakan.');

    $this->travel(8)->days();
    sendEgressMinutes($this->node, $this->project, $suspect, 2);
    expect(AbuseReport::query()->open()->count())->toBe(1);
});

test('a resolved finding is reported again only from minutes after that', function (): void {
    sendEgressMinutes($this->node, $this->project, scanCounts(), 3);
    app(CloseAbuseReportAction::class)->resolve($this->admin, AbuseReport::query()->sole(), 'Pemiliknya diminta berhenti.');

    // The scan goes on without a break; the first new minutes still rest on old ones.
    $this->travel(20)->seconds();
    sendEgressMinutes($this->node, $this->project, scanCounts(), 2);
    expect(AbuseReport::query()->open()->exists())->toBeFalse();

    sendEgressMinutes($this->node, $this->project, scanCounts(), 1);
    expect(AbuseReport::query()->open()->count())->toBe(1);
});

test('a severe scan suspends the project when that is on, and says so without an address', function (): void {
    enableEgressDetector(suspends: true);
    sendEgressMinutes($this->node, $this->project, scanCounts(), 2);
    expect($this->project->fresh()->status)->toBe(ProjectStatus::Active);

    sendEgressMinutes($this->node, $this->project, scanCounts(), 2);

    $report = AbuseReport::query()->sole();
    $request = ProjectControlRequest::query()->sole();
    $audit = AuditEvent::query()->where('action', 'project.suspend_requested')->sole();
    expect($this->project->fresh()->status)->toBe(ProjectStatus::Suspended)
        ->and($request)->actor_type->toBe('system')->actor_id->toBeNull()->reason->toBe(SuspendScanningProjectAction::REASON)
        ->and($audit)->actor_type->toBe('system')->actor_id->toBe('abuse:egress')->ip_address->toBeNull()->user_agent->toBeNull()
        ->and($report)->status->toBe(AbuseReportStatus::New)->project_control_request_id->toBe($request->id)
        ->and($report->events()->where('type', AbuseReportEventType::ProjectSuspended)->sole()->metadata)->toMatchArray(['automatic' => true, 'project_control_request_id' => $request->id])
        ->and(AgentCommand::query()->where('type', AgentCommandType::SleepProject)->sole()->isIdleSleep())->toBeFalse();

    Notification::assertSentTo($this->project->user, UserAlertNotification::class, fn (UserAlertNotification $notice): bool => str_contains(json_encode($notice->toArray($this->project->user)), 'otomatis oleh Sakala'));
    Notification::assertSentTo($this->project->user, ProjectSuspendedNotification::class, fn (ProjectSuspendedNotification $mail): bool => $mail->automatic
        && str_contains((string) $mail->toMail($this->project->user)->render(), 'secara otomatis'));

    // It can be appealed, and the admin sees that nobody made it.
    $this->actingAs($this->project->user, 'web')->postJson(appealsUrl($this->project), ['message' => 'Ini tugas kuliah.'])->assertCreated();
    $appeal = AbuseReport::query()->where('source', AbuseReportSource::Appeal)->sole();
    expect($appeal->category)->toBe(AbuseReportCategory::Scanning);
    $this->actingAs($this->admin, 'web')->getJson(abuseReportUrl($appeal))
        ->assertJsonPath('data.appeal.suspension.automatic', true)
        ->assertJsonPath('data.appeal.suspension.suspended_by', null)
        ->assertJsonPath('data.appeal.suspended_by_you', false);
    $this->getJson("/api/v1/admin/projects/{$this->project->id}")->assertOk()->assertJsonPath('data.control_requests.0.actor_id', null);
});

test('once an admin lifted it, the platform leaves the next suspension to people for a week', function (): void {
    enableEgressDetector(suspends: true);
    sendEgressMinutes($this->node, $this->project, scanCounts(), 3);
    liftSuspension($this->project);

    sendEgressMinutes($this->node, $this->project, scanCounts(), 6);
    expect($this->project->fresh()->status)->toBe(ProjectStatus::Active)
        ->and(AbuseReport::query()->sole()->occurrences)->toBeGreaterThan(3);

    $this->travel(8)->days();
    sendEgressMinutes($this->node, $this->project, scanCounts(), 3);
    expect($this->project->fresh()->status)->toBe(ProjectStatus::Suspended);
});

test('lifting a person\'s suspension holds the same way', function (): void {
    enableEgressDetector(suspends: true);
    suspendedProject($this->admin, $this->project);
    liftSuspension($this->project);

    sendEgressMinutes($this->node, $this->project, scanCounts(), 5);

    expect($this->project->fresh()->status)->toBe(ProjectStatus::Active)
        ->and(AbuseReport::query()->sole()->severity)->toBe(AbuseReportSeverity::High);
});

test('a suspension failing does not fail the heartbeat, and leaves the report', function (): void {
    enableEgressDetector(suspends: true);
    Exceptions::fake();
    ProjectControlRequest::creating(fn () => throw new RuntimeException('gagal'));

    sendEgressMinutes($this->node, $this->project, scanCounts(), 3);

    Exceptions::assertReported(RuntimeException::class);
    expect($this->project->fresh()->status)->toBe(ProjectStatus::Active)
        ->and(ProjectControlRequest::query()->exists())->toBeFalse()
        ->and(AbuseReport::query()->sole()->severity)->toBe(AbuseReportSeverity::High);
});

test('minutes go after fourteen days, also with the detector off', function (): void {
    sendEgressMinutes($this->node, $this->project, egressCounts(70, 1, 1, 1, [443 => 70]), 2);
    config(['sakala.abuse_reports.enabled' => false]);

    $this->travelTo(CarbonImmutable::parse('2026-12-25T09:01:30Z')->addDays(14));
    $this->artisan('abuse:prune')->expectsOutput('Pruned 1 minutes of outbound connection counts.')->assertSuccessful();

    expect(WorkloadEgressMinute::query()->count())->toBe(1);
});
