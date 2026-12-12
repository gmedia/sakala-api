<?php

declare(strict_types=1);

use App\Enums\DeploymentStatus;
use App\Enums\NotificationCategory;
use App\Enums\ProjectAlert;
use App\Enums\ProjectStatus;
use App\Enums\RuntimeStatus;
use App\Enums\UptimeFailureReason;
use App\Enums\UptimeIncidentEndReason;
use App\Enums\UptimeStatus;
use App\Enums\WorkspaceRole;
use App\Models\AgentNode;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\ProjectAlertMailWindow;
use App\Models\ProjectUptimeIncident;
use App\Models\ProjectUptimeState;
use App\Models\User;
use App\Notifications\Project\ProjectAlertMailNotification;
use App\Notifications\UserAlertNotification;
use App\Services\Uptime\UptimePolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/**
 * The uptime state machine as the heartbeat drives it: which checks count,
 * when an app is down or up again, and who hears about it.
 */
const UPTIME_NOW = '2026-12-05 08:00:00';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse(UPTIME_NOW, 'UTC'));
    config([
        'sakala.uptime.enabled' => true,
        'sakala.email_delivery_enabled' => true,
        'sakala.notifications.email_coalesce_minutes' => 30,
    ]);
    Notification::fake();
});

/** @param array<string, mixed> $overrides */
function uptimeProbe(Project $project, Deployment $deployment, string $outcome = 'up', array $overrides = []): array
{
    $down = $outcome === 'down';

    return [
        'project_id' => $project->id,
        'deployment_id' => $deployment->id,
        'checked_at' => now()->subSeconds(2)->toIso8601ZuluString(),
        'outcome' => $outcome,
        'status_code' => $down ? 502 : 200,
        'failure' => $down ? 'http_5xx' : null,
        'duration_ms' => 15,
        ...$overrides,
    ];
}

/** A heartbeat whose probe list is replaced outright, not merged. */
function uptimePayload(array $probes): array
{
    $payload = heartbeatPayload(['capabilities' => ['docker-runtime', 'workload-probes']]);
    $payload['metadata']['workloads']['probes'] = $probes;
    $payload['metadata']['detail_counts']['probes'] = count($probes);

    return $payload;
}

function sendUptimeProbes(AgentNode $node, array $probes): TestResponse
{
    return test()->withHeaders(idleSleepHeaders($node))
        ->postJson('/api/agent/v1/heartbeat', uptimePayload($probes));
}

/**
 * A heartbeat with probes and a complete crash report that lists the web
 * process of each deployment in $crashed (an empty list: nothing crashed).
 *
 * @param  list<Deployment>  $crashed
 */
function sendUptimeHeartbeat(AgentNode $node, array $probes, array $crashed): TestResponse
{
    $payload = uptimePayload($probes);
    $payload['metadata']['workloads']['crashed_details'] = array_map(fn (Deployment $deployment): array => [
        'project_id' => $deployment->project_id,
        'deployment_id' => $deployment->id,
        'exit_code' => 1,
        'oom_killed' => false,
        'finished_at' => now()->subSeconds(5)->toIso8601ZuluString(),
    ], $crashed);
    $payload['metadata']['detail_counts']['crashed_details'] = count($crashed);

    return test()->withHeaders(idleSleepHeaders($node))
        ->postJson('/api/agent/v1/heartbeat', $payload);
}

/**
 * One round per minute, each with one check of the project's active
 * deployment, the clock moving a minute after each.
 *
 * @param  list<string>  $outcomes
 */
function uptimeRounds(AgentNode $node, Project $project, Deployment $deployment, array $outcomes): void
{
    foreach ($outcomes as $outcome) {
        sendUptimeProbes($node, [uptimeProbe($project, $deployment, $outcome)])->assertOk();
        test()->travel(1)->minutes();
    }
}

function uptimeState(Project $project): ?ProjectUptimeState
{
    return ProjectUptimeState::query()->find($project->id);
}

/** @return list<ProjectAlertMailNotification> */
function uptimeMails(Project $project, ProjectAlert $alert): array
{
    return Notification::sent($project->user, ProjectAlertMailNotification::class)
        ->filter(fn (ProjectAlertMailNotification $mail): bool => $mail->data->alert === $alert)
        ->values()
        ->all();
}

function uptimeBells(Project $project, string $title): int
{
    return Notification::sent($project->user, UserAlertNotification::class)
        ->filter(fn (UserAlertNotification $bell): bool => $bell->category === NotificationCategory::ProjectUptime && $bell->title === $title)
        ->count();
}

// ─── Validation ──────────────────────────────────────────────────────────────

test('the agent example heartbeat is accepted as sent, never stored in node metadata, and its 3-of-4-down round trips the guard', function (bool $enabled): void {
    config(['sakala.uptime.enabled' => $enabled]);
    Log::spy();
    $fixture = agentHeartbeatFixture('workload-probes');
    $this->travelTo(CarbonImmutable::parse($fixture['sent_at']));
    $node = idleSleepNode();

    test()->withHeaders(idleSleepHeaders($node))->postJson('/api/agent/v1/heartbeat', $fixture)->assertOk();

    // The list is never stored; its count is, like `detail_counts.metrics`.
    expect($node->fresh()->metadata['workloads'])->not->toHaveKey('probes')
        ->and($node->fresh()->metadata['detail_counts']['probes'])->toBe(4)
        ->and($node->fresh()->capabilities)->toContain('workload-probes')
        ->and(ProjectUptimeState::query()->count())->toBe(0);
    Log::shouldNotHaveReceived('warning', ['uptime.probes_dropped', Mockery::any()]);

    if ($enabled) {
        Log::shouldHaveReceived('warning')->with('uptime.platform_guard', Mockery::on(fn (array $context): bool => $context['probes'] === 4 && $context['down'] === 3))->once();
    } else {
        Log::shouldNotHaveReceived('warning', ['uptime.platform_guard', Mockery::any()]);
    }
})->with(['on' => true, 'off' => false]);

test('a malformed probe list is dropped and logged, and the rest of the heartbeat is accepted', function (array $probeOverride, array $countOverride): void {
    Log::spy();
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);
    $payload = uptimePayload([uptimeProbe($project, $deployment, 'down', $probeOverride)]);
    $payload['metadata']['detail_counts'] = [...$payload['metadata']['detail_counts'], ...$countOverride];
    // The rest of the heartbeat still counts: the traffic report moves the project's last request.
    $payload['metadata']['workloads']['traffic'] = [[
        'project_id' => $project->id,
        'deployment_id' => $deployment->id,
        'last_request_at' => now()->subSeconds(5)->toIso8601ZuluString(),
    ]];
    $payload['metadata']['detail_counts']['traffic'] = 1;

    test()->withHeaders(idleSleepHeaders($node))->postJson('/api/agent/v1/heartbeat', $payload)->assertOk();

    expect(ProjectUptimeState::query()->count())->toBe(0)
        ->and($node->fresh()->metadata['workloads'])->not->toHaveKey('probes')
        ->and($node->fresh()->metadata['detail_counts'])->not->toHaveKey('probes')
        ->and($project->fresh()->last_request_at?->toIso8601ZuluString())->toBe(now()->subSeconds(5)->toIso8601ZuluString());
    Log::shouldHaveReceived('warning')->with('uptime.probes_dropped', Mockery::on(
        fn (array $context): bool => $context['agent_node_id'] === $node->id && $context['errors'] >= 1,
    ))->once();
})->with([
    'unknown outcome' => [['outcome' => 'flaky'], []],
    'up with a failure' => [['outcome' => 'up', 'status_code' => 200, 'failure' => 'timeout'], []],
    'down without a failure' => [['failure' => null], []],
    'unknown failure' => [['failure' => 'dns'], []],
    'status over 599' => [['status_code' => 600], []],
    'status under 100' => [['status_code' => 99], []],
    'status as a string' => [['status_code' => '502'], []],
    'duration as a string' => [['duration_ms' => '15'], []],
    'negative duration' => [['duration_ms' => -1], []],
    'not a uuid' => [['project_id' => 'abc'], []],
    'not a time' => [['checked_at' => 'yesterday-ish'], []],
    'an extra key' => [['replica' => 0], []],
    'count as a string' => [[], ['probes' => '1']],
    'negative count' => [[], ['probes' => -1]],
]);

test('an old and a new deployment of one project are both accepted, and only the active one counts', function (): void {
    Log::spy();
    $node = idleSleepNode();
    [$project, $active] = idleSleepProject($node, deploymentOverrides: ['sequence' => 2]);
    // The previous deployment's container still runs while finalization is deferred.
    $previous = Deployment::factory()->for($project)->create([
        'agent_node_id' => $node->id,
        'status' => DeploymentStatus::Succeeded,
        'sequence' => 1,
        'finalization_deferred' => true,
    ]);

    foreach (range(1, 3) as $round) {
        sendUptimeProbes($node, [
            uptimeProbe($project, $previous, 'down'),
            uptimeProbe($project, $active, 'up'),
        ])->assertOk();
        $this->travel(1)->minutes();
    }

    expect(uptimeState($project))
        ->status->toBe(UptimeStatus::Up)
        ->deployment_id->toBe($active->id)
        ->consecutive_failures->toBe(0)
        ->and(ProjectUptimeIncident::query()->count())->toBe(0);
    Log::shouldNotHaveReceived('warning', ['uptime.probes_dropped', Mockery::any()]);
});

test('two checks of one deployment in a round drop the list', function (): void {
    Log::spy();
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);

    sendUptimeProbes($node, [
        uptimeProbe($project, $deployment, 'down'),
        uptimeProbe($project, $deployment, 'down', ['deployment_id' => strtoupper($deployment->id)]),
    ])->assertOk();

    expect(ProjectUptimeState::query()->count())->toBe(0);
    Log::shouldHaveReceived('warning')->with('uptime.probes_dropped', Mockery::any())->once();
});

test('more than 200 probes drop the list, not the heartbeat', function (): void {
    Log::spy();
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);
    $probes = [];
    foreach (range(1, 201) as $index) {
        $probes[] = uptimeProbe($project, $deployment, 'up', ['project_id' => (string) Str::uuid()]);
    }

    sendUptimeProbes($node, $probes)->assertOk();

    Log::shouldHaveReceived('warning')->with('uptime.probes_dropped', Mockery::any())->once();
    expect($node->fresh()->metadata['workloads'])->not->toHaveKey('probes');
});

test('while uptime alerts are off, valid probes change nothing', function (): void {
    config(['sakala.uptime.enabled' => false]);
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);

    uptimeRounds($node, $project, $deployment, ['down', 'down', 'down']);

    expect(ProjectUptimeState::query()->count())->toBe(0)
        ->and(ProjectUptimeIncident::query()->count())->toBe(0);
    Notification::assertNothingSent();
});

// ─── Which checks count ──────────────────────────────────────────────────────

test('checks from a node that does not serve the active deployment, or of another deployment, are ignored', function (): void {
    $node = idleSleepNode();
    $other = idleSleepNode(['agent_id' => 'other-node', 'token_hash' => hash_hmac('sha256', 'other-token', (string) config('app.key'))]);
    [$project, $deployment] = idleSleepProject($node);
    $old = Deployment::factory()->for($project)->create(['agent_node_id' => $node->id, 'sequence' => 0, 'status' => DeploymentStatus::Succeeded]);

    foreach (range(1, 3) as $round) {
        test()->withHeaders(['Authorization' => 'Bearer other-token', 'X-Agent-Id' => $other->agent_id])
            ->postJson('/api/agent/v1/heartbeat', uptimePayload([uptimeProbe($project, $deployment, 'down')]))
            ->assertOk();
        $this->travel(1)->minutes();
    }
    uptimeRounds($node, $project, $old, ['down', 'down', 'down']);

    expect(uptimeState($project))->toBeNull();
});

test('the first answered check makes a new state up, without notifications', function (): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);

    uptimeRounds($node, $project, $deployment, ['up']);

    expect(uptimeState($project))
        ->status->toBe(UptimeStatus::Up)
        ->deployment_id->toBe($deployment->id)
        ->status_since->toIso8601ZuluString()->toBe('2026-12-05T07:59:58Z');
    Notification::assertNothingSent();
});

test('a project that is not active and running, or is deploying, is not monitored and its incident ends silently', function (string $change): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);
    uptimeRounds($node, $project, $deployment, ['down', 'down', 'down']);
    $incident = ProjectUptimeIncident::query()->sole();
    Notification::fake();

    match ($change) {
        'suspended' => $project->update(['status' => ProjectStatus::Suspended]),
        'sleeping' => $project->update(['runtime_status' => RuntimeStatus::Sleeping]),
        'stopped' => $project->update(['runtime_status' => RuntimeStatus::Stopped]),
        'crashed' => $project->update(['runtime_status' => RuntimeStatus::Crashed]),
        'deploying' => Deployment::factory()->for($project)->create([
            'agent_node_id' => $node->id, 'sequence' => 2, 'status' => DeploymentStatus::Building,
        ]),
    };
    uptimeRounds($node, $project, $deployment, ['up', 'up']);

    expect(uptimeState($project))
        ->status->toBe(UptimeStatus::NotMonitored)
        ->consecutive_failures->toBe(0)
        ->open_incident_id->toBeNull()
        ->and($incident->fresh())
        ->ended_reason->toBe(UptimeIncidentEndReason::NotMonitored)
        ->ended_at->not->toBeNull();
    Notification::assertNothingSent();
})->with(['suspended', 'sleeping', 'stopped', 'crashed', 'deploying']);

test('a round with at least 4 checks and half of them down is ignored and logged', function (): void {
    Log::spy();
    $node = idleSleepNode();
    $projects = [];
    foreach (range(1, 4) as $index) {
        $projects[] = idleSleepProject($node, deploymentOverrides: ['sequence' => $index]);
    }
    $round = fn (array $outcomes): array => array_map(
        fn (array $pair, string $outcome): array => uptimeProbe($pair[0], $pair[1], $outcome),
        $projects,
        $outcomes,
    );

    foreach (range(1, 3) as $ignored) {
        sendUptimeProbes($node, $round(['down', 'down', 'up', 'up']))->assertOk();
        $this->travel(1)->minutes();
    }

    expect(ProjectUptimeState::query()->count())->toBe(0);
    Log::shouldHaveReceived('warning')->with('uptime.platform_guard', Mockery::on(fn (array $context): bool => $context['probes'] === 4 && $context['down'] === 2))->times(3);

    // One down out of four is about that app.
    sendUptimeProbes($node, $round(['down', 'up', 'up', 'up']))->assertOk();

    expect(ProjectUptimeState::query()->count())->toBe(4)
        ->and(uptimeState($projects[0][0])->consecutive_failures)->toBe(1);
});

test('checks older than the stale limit, or already counted, are skipped', function (): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);

    sendUptimeProbes($node, [uptimeProbe($project, $deployment, 'down', ['checked_at' => now()->subMinutes(10)->toIso8601ZuluString()])])->assertOk();
    expect(uptimeState($project))->toBeNull();

    $repeat = uptimeProbe($project, $deployment, 'down');
    sendUptimeProbes($node, [$repeat])->assertOk();
    sendUptimeProbes($node, [$repeat])->assertOk();

    expect(uptimeState($project)->consecutive_failures)->toBe(1);
});

// ─── Down ────────────────────────────────────────────────────────────────────

test('three failed checks in a row open an incident at the first failure, ring the bell, and email once', function (): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);

    uptimeRounds($node, $project, $deployment, ['up', 'down', 'down']);
    expect(uptimeState($project)->status)->toBe(UptimeStatus::Up)
        ->and(ProjectUptimeIncident::query()->count())->toBe(0);

    uptimeRounds($node, $project, $deployment, ['down']);

    $state = uptimeState($project);
    $incident = ProjectUptimeIncident::query()->sole();

    expect($state)
        ->status->toBe(UptimeStatus::Down)
        ->consecutive_failures->toBe(3)
        ->open_incident_id->toBe($incident->id)
        ->last_failure_reason->toBe(UptimeFailureReason::Http5xx)
        ->last_status_code->toBe(502)
        ->status_since->toIso8601ZuluString()->toBe('2026-12-05T08:00:58Z')
        ->and($incident)
        ->started_at->toIso8601ZuluString()->toBe('2026-12-05T08:00:58Z')
        ->deployment_id->toBe($deployment->id)
        ->reason->toBe(UptimeFailureReason::Http5xx)
        ->status_code->toBe(502)
        ->ended_at->toBeNull()
        ->notified_at->not->toBeNull();

    $mails = uptimeMails($project, ProjectAlert::AppUnreachable);
    expect($mails)->toHaveCount(1)
        ->and($mails[0]->data->uptime?->failures)->toBe(3)
        ->and($mails[0]->data->uptime?->since->toIso8601ZuluString())->toBe('2026-12-05T08:00:58Z')
        ->and(uptimeBells($project, 'Aplikasi tidak menjawab'))->toBe(1);

    // Still down: nothing new.
    uptimeRounds($node, $project, $deployment, ['down', 'down']);
    expect(uptimeMails($project, ProjectAlert::AppUnreachable))->toHaveCount(1)
        ->and(uptimeState($project)->consecutive_failures)->toBe(5);
});

test('a crash mark left from before a restart does not hold back the down email', function (): void {
    // As after RestartProject of a crashed project: running again, while only
    // a complete crash report clears the mark, and these heartbeats carry none.
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node, deploymentOverrides: ['crash_notified_at' => now()->subMinutes(10)]);

    uptimeRounds($node, $project, $deployment, ['down', 'down', 'down', 'up', 'up']);

    expect(ProjectUptimeIncident::query()->sole())
        ->notified_at->not->toBeNull()
        ->recovery_notified_at->not->toBeNull()
        ->and(uptimeMails($project, ProjectAlert::AppUnreachable))->toHaveCount(1)
        ->and(uptimeMails($project, ProjectAlert::AppRecovered))->toHaveCount(1)
        ->and($deployment->fresh()->crash_notified_at)->not->toBeNull();
});

test('a crash reported with the third failed check sends only the crash email, however long it lasts', function (): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);
    uptimeRounds($node, $project, $deployment, ['down', 'down']);

    foreach (range(1, 3) as $round) {
        sendUptimeHeartbeat($node, [uptimeProbe($project, $deployment, 'down')], crashed: [$deployment])->assertOk();
        test()->travel(1)->minutes();
    }

    expect($project->fresh()->runtime_status)->toBe(RuntimeStatus::Crashed)
        ->and(uptimeState($project)->status)->toBe(UptimeStatus::NotMonitored)
        ->and(ProjectUptimeIncident::query()->exists())->toBeFalse()
        ->and(uptimeMails($project, ProjectAlert::AppCrashed))->toHaveCount(1)
        ->and(uptimeMails($project, ProjectAlert::AppUnreachable))->toBe([])
        ->and(uptimeBells($project, 'Aplikasi tidak menjawab'))->toBe(0);
});

test('once the crash report stops listing the deployment, its checks count again and a down is emailed', function (): void {
    // The agent stops listing a crash loop once the app stays up for its
    // stable window; an app that then fails its checks is a new problem.
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);
    sendUptimeHeartbeat($node, [uptimeProbe($project, $deployment, 'down')], crashed: [$deployment])->assertOk();
    test()->travel(1)->minutes();

    foreach (range(1, 3) as $round) {
        sendUptimeHeartbeat($node, [uptimeProbe($project, $deployment, 'down')], crashed: [])->assertOk();
        test()->travel(1)->minutes();
    }

    expect($project->fresh()->runtime_status)->toBe(RuntimeStatus::Running)
        ->and($deployment->fresh()->crash_notified_at)->toBeNull()
        ->and(uptimeState($project)->status)->toBe(UptimeStatus::Down)
        ->and(uptimeMails($project, ProjectAlert::AppCrashed))->toHaveCount(1)
        ->and(uptimeMails($project, ProjectAlert::AppUnreachable))->toHaveCount(1);
});

test('turning off the uptime email keeps the bell and sends no recovery email', function (): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);
    $project->user->update(['notification_email_preferences' => [NotificationCategory::ProjectUptime->value => false]]);

    uptimeRounds($node, $project, $deployment, ['down', 'down', 'down', 'up', 'up']);

    expect(ProjectUptimeIncident::query()->sole()->notified_at)->toBeNull()
        ->and(uptimeMails($project, ProjectAlert::AppUnreachable))->toBe([])
        ->and(uptimeMails($project, ProjectAlert::AppRecovered))->toBe([])
        ->and(uptimeBells($project, 'Aplikasi tidak menjawab'))->toBe(1);
});

// ─── Recovery ────────────────────────────────────────────────────────────────

test('two answered checks in a row close the incident as recovered and email the recovery', function (): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);

    // One answer between failures resets the count; it takes two in a row.
    uptimeRounds($node, $project, $deployment, ['down', 'down', 'down', 'up', 'down', 'up']);
    expect(uptimeState($project)->status)->toBe(UptimeStatus::Down);

    uptimeRounds($node, $project, $deployment, ['up']);

    $incident = ProjectUptimeIncident::query()->sole();
    expect(uptimeState($project))
        ->status->toBe(UptimeStatus::Up)
        ->open_incident_id->toBeNull()
        ->consecutive_failures->toBe(0)
        ->status_since->toIso8601ZuluString()->toBe('2026-12-05T08:05:58Z')
        ->and($incident)
        ->ended_reason->toBe(UptimeIncidentEndReason::Recovered)
        ->recovery_notified_at->not->toBeNull()
        ->ended_at->toIso8601ZuluString()->toBe('2026-12-05T08:05:58Z');

    $recovered = uptimeMails($project, ProjectAlert::AppRecovered);
    expect($recovered)->toHaveCount(1)
        ->and($recovered[0]->data->uptime?->recoveredAt?->toIso8601ZuluString())->toBe('2026-12-05T08:05:58Z')
        ->and(uptimeBells($project, 'Aplikasi menjawab lagi'))->toBe(1);
});

test('a flapping app gets one down email per coalescing window, and a recovery only after an emailed down', function (): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);

    // Down and up twice within 30 minutes.
    uptimeRounds($node, $project, $deployment, ['down', 'down', 'down', 'up', 'up', 'down', 'down', 'down', 'up', 'up']);

    $incidents = ProjectUptimeIncident::query()->orderBy('started_at')->get();
    expect($incidents)->toHaveCount(2)
        ->and($incidents[0]->notified_at)->not->toBeNull()
        ->and($incidents[1]->notified_at)->toBeNull()
        ->and(uptimeMails($project, ProjectAlert::AppUnreachable))->toHaveCount(1)
        ->and(uptimeMails($project, ProjectAlert::AppRecovered))->toHaveCount(1)
        ->and(uptimeBells($project, 'Aplikasi tidak menjawab'))->toBe(2);

    // After the window the next down email says how many were held back.
    $this->travel(30)->minutes();
    uptimeRounds($node, $project, $deployment, ['down', 'down', 'down']);

    $mails = uptimeMails($project, ProjectAlert::AppUnreachable);
    expect($mails)->toHaveCount(2)
        ->and($mails[1]->heldBack)->toBe(1);
});

test('the email goes to owners and the requester, the bell to owners and members, never viewers', function (): void {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $viewer = User::factory()->create();
    $team = teamWorkspace($owner, [[$member, WorkspaceRole::Member], [$viewer, WorkspaceRole::Viewer]]);
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node, ['workspace_id' => $team->id], ['requested_by' => $member->id], $owner);

    uptimeRounds($node, $project, $deployment, ['down', 'down', 'down']);

    Notification::assertSentTo($owner, ProjectAlertMailNotification::class);
    Notification::assertSentTo($member, ProjectAlertMailNotification::class);
    Notification::assertNotSentTo($viewer, ProjectAlertMailNotification::class);
    Notification::assertSentTo($member, UserAlertNotification::class);
    Notification::assertNotSentTo($viewer, UserAlertNotification::class);
});

// ─── Steady state ────────────────────────────────────────────────────────────

test('in the steady state last_checked_at is written at most every 5 minutes', function (): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);

    uptimeRounds($node, $project, $deployment, ['up', 'up']);
    $written = uptimeState($project)->last_checked_at;

    // Rounds 60 to 240 seconds after the stored check.
    uptimeRounds($node, $project, $deployment, ['up', 'up', 'up', 'up']);
    expect(uptimeState($project)->last_checked_at->equalTo($written))->toBeTrue();

    uptimeRounds($node, $project, $deployment, ['up']);
    expect(uptimeState($project)->last_checked_at->diffInSeconds($written, true))->toBeGreaterThanOrEqual(300);
});

test('only state rows of projects this node serves are locked', function (): void {
    $node = idleSleepNode();
    $other = idleSleepNode(['agent_id' => 'other-node', 'token_hash' => hash_hmac('sha256', 'other-token', (string) config('app.key'))]);
    [$served, $servedDeployment] = idleSleepProject($node);
    [$elsewhere, $elsewhereDeployment] = idleSleepProject($other);
    ProjectUptimeState::factory()->for($elsewhere)->create();
    $locked = [];
    DB::listen(function (QueryExecuted $query) use (&$locked): void {
        if (str_contains($query->sql, 'project_uptime_states') && str_contains(strtolower($query->sql), 'for update')) {
            $locked = [...$locked, ...$query->bindings];
        }
    });

    sendUptimeProbes($node, [
        uptimeProbe($served, $servedDeployment, 'up'),
        uptimeProbe($elsewhere, $elsewhereDeployment, 'up'),
    ])->assertOk();

    expect($locked)->not->toContain($elsewhere->id);
    if (DB::getDriverName() === 'pgsql') {
        expect($locked)->toContain($served->id);
    }
});

test('the recovery is only recorded as emailed when the coalescer let the email go', function (): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);
    // A recovery email of this project went out a minute ago: the next one is held back.
    ProjectAlertMailWindow::query()->create([
        'user_id' => $project->user_id,
        'project_id' => $project->id,
        'alert' => ProjectAlert::AppRecovered->value,
        'suppressed_count' => 0,
        'last_sent_at' => now()->subMinute(),
    ]);

    uptimeRounds($node, $project, $deployment, ['down', 'down', 'down', 'up', 'up']);

    expect(ProjectUptimeIncident::query()->sole())
        ->notified_at->not->toBeNull()
        ->recovery_notified_at->toBeNull()
        ->ended_reason->toBe(UptimeIncidentEndReason::Recovered)
        ->and(uptimeMails($project, ProjectAlert::AppRecovered))->toBe([]);
});

test('a stale limit below 2.5 probe intervals of the slowest agent is raised to it', function (): void {
    expect(UptimePolicy::MIN_STALE_AFTER_SECONDS)->toBe((int) (UptimePolicy::STALE_INTERVALS * UptimePolicy::AGENT_MAX_PROBE_INTERVAL_SECONDS));

    config(['sakala.uptime.stale_after_seconds' => 60]);
    expect(app(UptimePolicy::class)->staleAfterSeconds())->toBe(300);

    config(['sakala.uptime.stale_after_seconds' => 900]);
    expect(app(UptimePolicy::class)->staleAfterSeconds())->toBe(900);
});
