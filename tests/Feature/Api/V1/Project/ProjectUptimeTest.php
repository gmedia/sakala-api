<?php

declare(strict_types=1);

use App\Enums\DeploymentStatus;
use App\Enums\ProjectStatus;
use App\Enums\RuntimeStatus;
use App\Enums\UptimeFailureReason;
use App\Enums\UptimeIncidentEndReason;
use App\Enums\UptimeStatus;
use App\Enums\UserRole;
use App\Enums\WorkspaceRole;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\ProjectUptimeIncident;
use App\Models\ProjectUptimeState;
use App\Models\User;
use App\Services\Uptime\UptimePolicy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-05 08:00:00', 'UTC'));
    config(['sakala.uptime.enabled' => true]);
});

/** @return array{Project, Deployment} A running project on a node that probes. */
function uptimeReadProject(array $projectOverrides = [], array $nodeCapabilities = ['docker-runtime', UptimePolicy::CAPABILITY]): array
{
    $node = idleSleepNode(['capabilities' => $nodeCapabilities]);

    return idleSleepProject($node, $projectOverrides);
}

function uptimeUrl(Project $project): string
{
    return "/api/v1/app/projects/{$project->id}/uptime";
}

test('the endpoint answers 404 while uptime alerts are off', function (): void {
    config(['sakala.uptime.enabled' => false]);
    [$project] = uptimeReadProject();

    $this->actingAs($project->user)->getJson(uptimeUrl($project))->assertNotFound();
});

test('owners, members, viewers, and admins may read it; others may not', function (string $who, int $status): void {
    $owner = User::factory()->create();
    $team = teamWorkspace($owner);
    [$project] = uptimeReadProject(['workspace_id' => $team->id]);
    $reader = match ($who) {
        'admin' => User::factory()->create(['role' => UserRole::Admin]),
        'stranger' => User::factory()->create(),
        default => tap(User::factory()->create(), fn (User $user) => addWorkspaceMember($team, $user, WorkspaceRole::from($who))),
    };

    $this->actingAs($reader)->getJson(uptimeUrl($project))->assertStatus($status);
})->with([
    'member' => ['member', 200],
    'viewer' => ['viewer', 200],
    'admin' => ['admin', 200],
    'stranger' => ['stranger', 403],
]);

test('a down app shows its state, last failure, incidents, downtime, and policy', function (): void {
    [$project, $deployment] = uptimeReadProject();
    $open = ProjectUptimeIncident::factory()->for($project)->create([
        'deployment_id' => $deployment->id,
        'started_at' => now()->subMinutes(10),
        'notified_at' => now()->subMinutes(8),
    ]);
    // 30 minutes down yesterday, recovered; and one 8 days ago, outside the window.
    $yesterday = ProjectUptimeIncident::factory()->for($project)->recovered(30)->create([
        'started_at' => now()->subDay(),
        'reason' => UptimeFailureReason::Timeout,
        'status_code' => null,
    ]);
    ProjectUptimeIncident::factory()->for($project)->recovered(5)->create(['started_at' => now()->subDays(8)]);
    ProjectUptimeState::factory()->for($project)->create([
        'status' => UptimeStatus::Down,
        'deployment_id' => $deployment->id,
        'consecutive_failures' => 12,
        'consecutive_successes' => 0,
        'failing_since' => now()->subMinutes(10),
        'status_since' => now()->subMinutes(10),
        'last_checked_at' => now()->subSeconds(20),
        'last_failure_reason' => UptimeFailureReason::Http5xx,
        'last_status_code' => 503,
        'last_failure_at' => now()->subSeconds(20),
        'open_incident_id' => $open->id,
    ]);

    $this->actingAs($project->user)->getJson(uptimeUrl($project))
        ->assertOk()
        ->assertExactJson(['data' => [
            'status' => 'down',
            'not_monitored_reason' => null,
            'status_since' => now()->subMinutes(10)->toISOString(),
            'last_checked_at' => now()->subSeconds(20)->toISOString(),
            'consecutive_failures' => 12,
            'last_failure' => [
                'reason' => 'http_5xx',
                'status_code' => 503,
                'checked_at' => now()->subSeconds(20)->toISOString(),
            ],
            'downtime_seconds_7d' => 10 * 60 + 30 * 60,
            'incidents' => [
                [
                    'id' => $open->id,
                    'deployment_id' => $deployment->id,
                    'started_at' => now()->subMinutes(10)->toISOString(),
                    'ended_at' => null,
                    'reason' => 'http_5xx',
                    'status_code' => 502,
                    'ended_reason' => null,
                    'notified' => true,
                ],
                [
                    'id' => $yesterday->id,
                    'deployment_id' => null,
                    'started_at' => now()->subDay()->toISOString(),
                    'ended_at' => now()->subDay()->addMinutes(30)->toISOString(),
                    'reason' => 'timeout',
                    'status_code' => null,
                    'ended_reason' => 'recovered',
                    'notified' => false,
                ],
            ],
            'policy' => ['failures_before_alert' => 3, 'successes_before_recovery' => 2],
        ]]);
});

test('an incident that started before the window counts only its part inside it', function (): void {
    [$project] = uptimeReadProject();
    ProjectUptimeIncident::factory()->for($project)->create([
        'started_at' => now()->subDays(8),
        'ended_at' => now()->subDays(7)->addHour(),
        'ended_reason' => UptimeIncidentEndReason::NotMonitored,
    ]);

    $this->actingAs($project->user)->getJson(uptimeUrl($project))
        ->assertJsonPath('data.downtime_seconds_7d', 3600)
        ->assertJsonCount(1, 'data.incidents');
});

test('at most 20 incidents are listed, newest first', function (): void {
    [$project] = uptimeReadProject();
    foreach (range(1, 25) as $hour) {
        ProjectUptimeIncident::factory()->for($project)->recovered(1)->create(['started_at' => now()->subHours($hour)]);
    }

    $incidents = $this->actingAs($project->user)->getJson(uptimeUrl($project))->json('data.incidents');

    expect($incidents)->toHaveCount(20)
        ->and($incidents[0]['started_at'])->toBe(now()->subHour()->toISOString());
});

test('without any check yet the status is unknown', function (): void {
    [$project] = uptimeReadProject();

    $this->actingAs($project->user)->getJson(uptimeUrl($project))
        ->assertJsonPath('data.status', 'unknown')
        ->assertJsonPath('data.not_monitored_reason', null)
        ->assertJsonPath('data.status_since', null)
        ->assertJsonPath('data.last_failure', null)
        ->assertJsonPath('data.consecutive_failures', 0)
        ->assertJsonPath('data.incidents', []);
});

test('the reason an app is not monitored comes from the project first', function (string $case, string $reason): void {
    [$project, $deployment] = uptimeReadProject();
    ProjectUptimeState::factory()->for($project)->create(['status' => UptimeStatus::Up]);

    match ($case) {
        'suspended' => $project->update(['status' => ProjectStatus::Suspended]),
        'sleeping' => $project->update(['runtime_status' => RuntimeStatus::Sleeping]),
        'stopped' => $project->update(['runtime_status' => RuntimeStatus::Stopped]),
        'crashed' => $project->update(['runtime_status' => RuntimeStatus::Crashed]),
        'deploying' => Deployment::factory()->for($project)->create(['sequence' => 2, 'status' => DeploymentStatus::Building]),
        'node_unsupported' => $deployment->agentNode->update(['capabilities' => ['docker-runtime']]),
        'no_recent_checks' => ProjectUptimeState::query()->whereKey($project->id)->update(['status' => UptimeStatus::NotMonitored]),
    };

    $this->actingAs($project->user)->getJson(uptimeUrl($project))
        ->assertJsonPath('data.status', 'not_monitored')
        ->assertJsonPath('data.not_monitored_reason', $reason);
})->with([
    'suspended' => ['suspended', 'suspended'],
    'sleeping' => ['sleeping', 'sleeping'],
    'stopped' => ['stopped', 'stopped'],
    'crashed' => ['crashed', 'stopped'],
    'deploying' => ['deploying', 'deploying'],
    'node without probes' => ['node_unsupported', 'node_unsupported'],
    'no recent checks' => ['no_recent_checks', 'no_recent_checks'],
]);

test('pilot limits describe uptime alerts', function (): void {
    config(['sakala.uptime.enabled' => false]);

    $this->actingAs(User::factory()->create(), 'web')
        ->getJson('/api/v1/app/pilot-limits')
        ->assertOk()
        ->assertJsonPath('data.uptime', [
            'enabled' => false,
            'failures_before_alert' => 3,
            'successes_before_recovery' => 2,
        ]);

    config([
        'sakala.uptime.enabled' => true,
        'sakala.uptime.failures_before_alert' => '5',
        'sakala.uptime.successes_before_recovery' => '',
    ]);

    $this->getJson('/api/v1/app/pilot-limits')
        ->assertJsonPath('data.uptime', [
            'enabled' => true,
            'failures_before_alert' => 5,
            'successes_before_recovery' => 2,
        ]);
});
