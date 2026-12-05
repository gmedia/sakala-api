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
use App\Models\ProjectUptimeIncident;
use App\Models\ProjectUptimeState;
use App\Models\User;
use App\Notifications\Project\ProjectAlertMailNotification;
use App\Notifications\UserAlertNotification;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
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

test('the probe fixture is accepted and never stored in the node metadata', function (bool $enabled): void {
    config(['sakala.uptime.enabled' => $enabled]);
    $node = idleSleepNode();
    $fixture = agentHeartbeatFixture('workload-probes');
    $payload = heartbeatPayload(['capabilities' => $fixture['capabilities']]);
    $payload['metadata']['workloads']['probes'] = $fixture['metadata']['workloads']['probes'];
    $payload['metadata']['detail_counts']['probes'] = $fixture['metadata']['detail_counts']['probes'];

    test()->withHeaders(idleSleepHeaders($node))->postJson('/api/agent/v1/heartbeat', $payload)->assertOk();

    expect($node->fresh()->metadata['workloads'])->not->toHaveKey('probes')
        ->and($node->fresh()->capabilities)->toContain('workload-probes');
})->with(['on' => true, 'off' => false]);

test('malformed probes reject the heartbeat, also while uptime alerts are off', function (array $override, string $field): void {
    config(['sakala.uptime.enabled' => false]);
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);

    sendUptimeProbes($node, [uptimeProbe($project, $deployment, 'up', $override)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(["metadata.workloads.probes.0.{$field}"]);
})->with([
    'unknown outcome' => [['outcome' => 'flaky'], 'outcome'],
    'up with a failure' => [['failure' => 'timeout'], 'failure'],
    'down without a failure' => [['outcome' => 'down', 'failure' => null], 'failure'],
    'unknown failure' => [['outcome' => 'down', 'failure' => 'dns'], 'failure'],
    'status over 599' => [['status_code' => 600], 'status_code'],
    'status under 100' => [['status_code' => 99], 'status_code'],
    'negative duration' => [['duration_ms' => -1], 'duration_ms'],
    'not a uuid' => [['project_id' => 'abc'], 'project_id'],
    'not a time' => [['checked_at' => 'yesterday-ish'], 'checked_at'],
]);

test('more than 200 probes reject the heartbeat', function (): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);

    sendUptimeProbes($node, array_fill(0, 201, uptimeProbe($project, $deployment)))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['metadata.workloads.probes']);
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

test('a crash email already sent for the deployment holds back the down email, and so the recovery email', function (): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node, deploymentOverrides: ['crash_notified_at' => now()]);

    uptimeRounds($node, $project, $deployment, ['down', 'down', 'down', 'up', 'up']);

    expect(ProjectUptimeIncident::query()->sole())
        ->notified_at->toBeNull()
        ->ended_reason->toBe(UptimeIncidentEndReason::Recovered)
        ->and(uptimeMails($project, ProjectAlert::AppUnreachable))->toBe([])
        ->and(uptimeMails($project, ProjectAlert::AppRecovered))->toBe([])
        ->and(uptimeBells($project, 'Aplikasi tidak menjawab'))->toBe(1)
        ->and(uptimeBells($project, 'Aplikasi menjawab lagi'))->toBe(1);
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
