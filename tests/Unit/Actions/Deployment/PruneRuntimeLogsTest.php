<?php

declare(strict_types=1);

use App\Actions\Deployment\PruneDeploymentLogsAction;
use App\Enums\DeploymentStatus;
use App\Models\Deployment;
use App\Models\DeploymentLog;
use App\Models\Project;
use App\Models\ProjectRuntimeLogDay;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Retention of runtime lines: rolling 7 days while runtime log search is on,
 * exactly the old terminal-deployment rule while it is off.
 *
 * @return array{project: Project, live: Deployment, superseded: Deployment}
 */
function runtimePruneScene(): array
{
    CarbonImmutable::setTestNow('2026-12-20 12:00:00');
    $now = CarbonImmutable::now();
    $project = Project::factory()->create();

    // Deployed 30 days ago and still live: `succeeded`, finished long ago.
    $live = Deployment::factory()->for($project)->create([
        'sequence' => 2,
        'status' => DeploymentStatus::Succeeded,
        'finished_at' => $now->subDays(30),
        'created_at' => $now->subDays(30),
    ]);
    $superseded = Deployment::factory()->for($project)->create([
        'sequence' => 1,
        'status' => DeploymentStatus::Succeeded,
        'finished_at' => $now->subDays(40),
        'created_at' => $now->subDays(40),
    ]);

    $line = static fn (Deployment $deployment, int $sequence, bool $runtime, CarbonImmutable $at): DeploymentLog => DeploymentLog::factory()->create([
        'deployment_id' => $deployment->id,
        'project_id' => $project->id,
        'runtime' => $runtime,
        'sequence' => $sequence,
        'recorded_at' => $at,
    ]);

    // The live deployment: its build log, runtime lines of 10 days ago, and of yesterday.
    $line($live, 1, false, $now->subDays(30));
    $line($live, 2, true, $now->subDays(10));
    $line($live, 3, true, $now->subDays(9));
    $line($live, 4, true, $now->subDay());
    $line($live, 5, true, $now->subHour());
    // The superseded deployment: build and old runtime lines.
    $line($superseded, 1, false, $now->subDays(40));
    $line($superseded, 2, true, $now->subDays(31));

    foreach ([12, 9, 8, 7, 0] as $daysAgo) {
        ProjectRuntimeLogDay::query()->create([
            'project_id' => $project->id,
            'day' => $now->subDays($daysAgo)->format('Y-m-d'),
        ]);
    }

    return compact('project', 'live', 'superseded');
}

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

test('with search off the terminal rule deletes every line of an old deployment, runtime or not', function (): void {
    ['live' => $live, 'superseded' => $superseded] = runtimePruneScene();

    $result = app(PruneDeploymentLogsAction::class)->handle(days: 7);

    expect($result->runtimeRolling)->toBeFalse()
        ->and($result->prunedLogsCount)->toBe(7)
        ->and($result->prunedRuntimeLogsCount)->toBe(0)
        ->and($result->prunedRuntimeUsageDaysCount)->toBe(0)
        ->and(DeploymentLog::query()->whereIn('deployment_id', [$live->id, $superseded->id])->count())->toBe(0)
        ->and(ProjectRuntimeLogDay::query()->count())->toBe(5);
});

test('with search on runtime lines are kept 7 days rolling, also of a live deployment', function (): void {
    config(['sakala.runtime_log_search.enabled' => true]);
    ['live' => $live, 'superseded' => $superseded] = runtimePruneScene();

    $result = app(PruneDeploymentLogsAction::class)->handle(days: 7, batchSize: 1);

    expect($result->runtimeRolling)->toBeTrue()
        // Build lines of both deployments, by the terminal rule.
        ->and($result->prunedLogsCount)->toBe(2)
        // Runtime lines of 10, 9, and 31 days ago, one per batch.
        ->and($result->prunedRuntimeLogsCount)->toBe(3)
        ->and(DeploymentLog::query()->where('deployment_id', $live->id)->orderBy('sequence')->pluck('sequence')->all())->toBe([4, 5])
        ->and(DeploymentLog::query()->where('deployment_id', $superseded->id)->count())->toBe(0);

    // Usage rows older than today - 8 go: 12 and 9 days ago.
    expect($result->prunedRuntimeUsageDaysCount)->toBe(2)
        ->and(ProjectRuntimeLogDay::query()->orderBy('day')->pluck('day')->all())->toBe(['2026-12-12', '2026-12-13', '2026-12-20']);
});

test('a dry run with search on counts both rules without deleting', function (): void {
    config(['sakala.runtime_log_search.enabled' => true]);
    runtimePruneScene();

    $result = app(PruneDeploymentLogsAction::class)->handle(days: 7, dryRun: true);

    expect($result->isDryRun)->toBeTrue()
        ->and($result->prunedLogsCount)->toBe(2)
        ->and($result->prunedRuntimeLogsCount)->toBe(3)
        ->and($result->prunedRuntimeUsageDaysCount)->toBe(2)
        ->and(DeploymentLog::query()->count())->toBe(7)
        ->and(ProjectRuntimeLogDay::query()->count())->toBe(5);
});

test('the command prints the same table as before while search is off, and runtime rows while it is on', function (): void {
    runtimePruneScene();

    $this->artisan('pilot:prune-logs', ['--dry-run' => true])
        ->expectsTable(['Metric', 'Count'], [
            ['Affected Deployments', '2'],
            ['Deployment Logs Eligible', '7'],
            ['Deployment Events Eligible', '0'],
        ])
        ->assertSuccessful();

    config(['sakala.runtime_log_search.enabled' => true]);

    $this->artisan('pilot:prune-logs', ['--dry-run' => true])
        ->expectsTable(['Metric', 'Count'], [
            ['Affected Deployments', '2'],
            ['Deployment Logs Eligible', '2'],
            ['Deployment Events Eligible', '0'],
            ['Runtime Logs Eligible', '3'],
            ['Runtime Usage Days Eligible', '2'],
        ])
        ->assertSuccessful();
});
