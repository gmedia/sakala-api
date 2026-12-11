<?php

declare(strict_types=1);

use App\Enums\ProjectAlert;
use App\Enums\RuntimeStatus;
use App\Enums\UptimeIncidentEndReason;
use App\Enums\UptimeStatus;
use App\Models\AgentNode;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\ProjectUptimeIncident;
use App\Models\ProjectUptimeState;
use App\Notifications\Project\ProjectAlertMailNotification;
use App\Notifications\UserAlertNotification;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

/**
 * Every notifier path a heartbeat reaches (web crash, worker crash, uptime
 * down and recovery) with lazy loading forbidden, as staging runs it, and
 * with more than one project in the round: Eloquent only flags a lazy load
 * on a model that came from a query returning several rows, which a
 * single-project test never builds. The in-app notification and the email
 * must go out, and the heartbeat must answer 200.
 */
const STRICT_NOW = '2026-12-11 15:00:00';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse(STRICT_NOW, 'UTC'));
    config([
        'sakala.uptime.enabled' => true,
        'sakala.email_delivery_enabled' => true,
        'sakala.notifications.email_coalesce_minutes' => 30,
    ]);
    Model::preventLazyLoading();
    Notification::fake();
});

/** @return list<array{Project, Deployment}> */
function strictModeProjects(AgentNode $node, int $count = 2): array
{
    $pairs = [];

    foreach (range(1, $count) as $sequence) {
        $pairs[] = idleSleepProject($node, deploymentOverrides: ['sequence' => $sequence]);
    }

    return $pairs;
}

/** One check of the deployment, two seconds ago. */
function strictModeProbe(Project $project, Deployment $deployment, string $outcome): array
{
    $down = $outcome === 'down';

    return [
        'project_id' => $project->id,
        'deployment_id' => $deployment->id,
        'checked_at' => now()->subSeconds(2)->toIso8601ZuluString(),
        'outcome' => $outcome,
        'status_code' => $down ? 500 : 200,
        'failure' => $down ? 'http_5xx' : null,
        'duration_ms' => 15,
    ];
}

function strictModeProbes(array $probes): array
{
    $payload = heartbeatPayload(['capabilities' => ['docker-runtime', 'workload-probes']]);
    $payload['metadata']['workloads']['probes'] = $probes;
    $payload['metadata']['detail_counts']['probes'] = count($probes);

    return $payload;
}

/**
 * A crash report with one item per pair; $extra makes them worker items.
 *
 * @param  list<array{Project, Deployment}>  $pairs
 */
function strictModeCrashes(array $pairs, array $extra = []): array
{
    $payload = heartbeatPayload();
    $payload['metadata']['workloads']['crashed_details'] = array_map(fn (array $pair): array => [
        'project_id' => $pair[0]->id,
        'deployment_id' => $pair[1]->id,
        'exit_code' => 1,
        'oom_killed' => false,
        'finished_at' => now()->subSeconds(5)->toIso8601ZuluString(),
        ...$extra,
    ], $pairs);
    $payload['metadata']['detail_counts']['crashed_details'] = count($pairs);

    return $payload;
}

function strictModeHeartbeat(AgentNode $node, array $payload): void
{
    test()->withHeaders(idleSleepHeaders($node))
        ->postJson('/api/agent/v1/heartbeat', $payload)
        ->assertOk();
}

/**
 * Titles of the in-app notifications sent to the project's creator, the
 * owner of its personal workspace.
 *
 * @return list<string>
 */
function strictModeBells(Project $project): array
{
    return Notification::sent($project->user, UserAlertNotification::class)
        ->map(fn (UserAlertNotification $bell): string => $bell->title)
        ->values()
        ->all();
}

test('uptime down and recovery notify and email under strict mode with several projects in the round', function (): void {
    $node = idleSleepNode();
    [[$failing, $failingDeployment], [$healthy, $healthyDeployment]] = strictModeProjects($node);

    foreach (['down', 'down', 'down', 'up', 'up'] as $outcome) {
        strictModeHeartbeat($node, strictModeProbes([
            strictModeProbe($failing, $failingDeployment, $outcome),
            strictModeProbe($healthy, $healthyDeployment, 'up'),
        ]));

        if ($outcome === 'down' && ProjectUptimeIncident::query()->exists()) {
            expect(ProjectUptimeState::query()->find($failing->id)->status)->toBe(UptimeStatus::Down)
                ->and(strictModeBells($failing))->toBe(['Aplikasi tidak menjawab']);
        }

        $this->travel(1)->minutes();
    }

    $incident = ProjectUptimeIncident::query()->sole();

    expect(ProjectUptimeState::query()->find($failing->id)->status)->toBe(UptimeStatus::Up)
        ->and(ProjectUptimeState::query()->find($healthy->id)->status)->toBe(UptimeStatus::Up)
        ->and($incident->project_id)->toBe($failing->id)
        ->and($incident->ended_reason)->toBe(UptimeIncidentEndReason::Recovered)
        ->and($incident->notified_at)->not->toBeNull()
        ->and($incident->recovery_notified_at)->not->toBeNull()
        ->and(strictModeBells($failing))->toBe(['Aplikasi tidak menjawab', 'Aplikasi menjawab lagi'])
        ->and(strictModeBells($healthy))->toBe([]);

    $alerts = Notification::sent($failing->user, ProjectAlertMailNotification::class)
        ->map(fn (ProjectAlertMailNotification $mail): ProjectAlert => $mail->data->alert)
        ->all();
    expect($alerts)->toBe([ProjectAlert::AppUnreachable, ProjectAlert::AppRecovered]);
    Notification::assertNothingSentTo($healthy->user);
});

test('web crashes of several projects in one heartbeat notify and email under strict mode', function (): void {
    $node = idleSleepNode();
    $pairs = strictModeProjects($node);

    strictModeHeartbeat($node, strictModeCrashes($pairs));

    foreach ($pairs as [$project, $deployment]) {
        expect($project->fresh()->runtime_status)->toBe(RuntimeStatus::Crashed)
            ->and($deployment->fresh()->crash_notified_at)->not->toBeNull()
            ->and(strictModeBells($project))->toBe(['Aplikasi berhenti']);
        Notification::assertSentTo($project->user, ProjectAlertMailNotification::class, fn (ProjectAlertMailNotification $mail): bool => $mail->data->alert === ProjectAlert::AppCrashed);
    }
});

test('worker crashes of several deployments in one heartbeat notify and email under strict mode', function (): void {
    enableWorkersAndSchedules();
    $node = idleSleepNode();
    $pairs = strictModeProjects($node);

    strictModeHeartbeat($node, strictModeCrashes($pairs, ['process' => 'queue', 'restart_count' => 4, 'running' => false]));

    foreach ($pairs as [$project, $deployment]) {
        expect($project->fresh()->runtime_status)->toBe(RuntimeStatus::Running)
            ->and($deployment->fresh()->crashed_processes)->toHaveKey('queue')
            ->and(strictModeBells($project))->toBe(['Worker berhenti']);
        Notification::assertSentTo($project->user, ProjectAlertMailNotification::class, fn (ProjectAlertMailNotification $mail): bool => $mail->data->alert === ProjectAlert::WorkerCrashed);
    }
});

test('a recipient lookup that fails waits for the commit, is reported, and never fails the heartbeat', function (): void {
    Exceptions::fake();
    $node = idleSleepNode();
    [[$failing, $failingDeployment], [$healthy, $healthyDeployment]] = strictModeProjects($node);
    $round = fn (): array => strictModeProbes([
        strictModeProbe($failing, $failingDeployment, 'down'),
        strictModeProbe($healthy, $healthyDeployment, 'up'),
    ]);

    foreach (range(1, 2) as $quiet) {
        strictModeHeartbeat($node, $round());
        $this->travel(1)->minutes();
    }

    // From here every lookup of who to tell fails. Inside the heartbeat
    // transaction that would answer 500 and roll back the down transition
    // (on PostgreSQL even a caught query error aborts it), so the lookup
    // must also run outside it: at the test's own transaction level, not
    // the heartbeat's.
    $outside = DB::transactionLevel();
    $levels = [];
    DB::listen(function (QueryExecuted $query) use (&$levels): void {
        if (str_contains($query->sql, 'workspace_members')) {
            $levels[] = DB::transactionLevel();

            throw new RuntimeException('recipient lookup failed');
        }
    });
    strictModeHeartbeat($node, $round());

    expect($levels)->not->toBeEmpty()
        ->and(array_unique($levels))->toBe([$outside]);

    expect(ProjectUptimeState::query()->find($failing->id)->status)->toBe(UptimeStatus::Down)
        ->and(ProjectUptimeIncident::query()->sole()->project_id)->toBe($failing->id)
        ->and(strictModeBells($failing))->toBe([]);
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'recipient lookup failed');
});
