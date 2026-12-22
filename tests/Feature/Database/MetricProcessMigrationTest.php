<?php

declare(strict_types=1);

use App\Models\Deployment;
use App\Models\ProjectMetricHour;
use App\Models\ProjectMetricMinute;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

/**
 * What a container of the release before `process` (v0.15.2) writes, against
 * the migrated schema: during a rollout, and after a rollback. Its statement
 * is spelled out here on purpose; do not follow the current models.
 *
 * @param  array<string, mixed>  $overrides
 */
function previousReleaseMetricUpsert(string $table, Deployment $deployment, CarbonImmutable $bucket, array $overrides = []): void
{
    DB::table($table)->upsert(
        [[
            'project_id' => $deployment->project_id,
            'deployment_id' => $deployment->id,
            'replica' => 0,
            'bucket' => $bucket->toDateTimeString(),
            'sample_count' => 2,
            'cpu_percent_sum' => 20.0,
            'cpu_percent_max' => 15.0,
            'memory_bytes_sum' => 2000,
            'memory_bytes_max' => 1500,
            'memory_limit_bytes' => 4000,
            'restart_count' => 1,
            'last_sampled_at' => $bucket->addSeconds(40)->toDateTimeString(),
            ...$overrides,
        ]],
        ['deployment_id', 'replica', 'bucket'],
    );
}

test('the previous release still inserts and updates metric rows, all as web', function (): void {
    [, $deployment] = idleSleepProject(idleSleepNode());
    $hour = CarbonImmutable::parse('2026-12-22 10:00:00', 'UTC');

    // Its own row first, then one this release wrote.
    previousReleaseMetricUpsert('project_metric_minutes', $deployment, $hour);
    metricMinuteRow($deployment, $hour->addMinute());
    previousReleaseMetricUpsert('project_metric_minutes', $deployment, $hour->addMinute());
    previousReleaseMetricUpsert('project_metric_hours', $deployment, $hour, ['restarts' => 0]);
    metricHourRow($deployment, $hour->addHour(), ['active_minutes' => 7]);
    previousReleaseMetricUpsert('project_metric_hours', $deployment, $hour->addHour(), ['restarts' => 0]);

    expect(ProjectMetricMinute::query()->pluck('process')->all())->toBe(['web', 'web'])
        ->and(ProjectMetricMinute::query()->pluck('sample_count')->all())->toBe([2, 2])
        ->and(ProjectMetricHour::query()->orderBy('bucket')->get(['process', 'sample_count', 'active_minutes'])->toArray())->toBe([
            ['process' => 'web', 'sample_count' => 2, 'active_minutes' => null],
            ['process' => 'web', 'sample_count' => 2, 'active_minutes' => 7],
        ]);
});

test('running the migration again after its columns exist changes nothing', function (): void {
    if (DB::getDriverName() === 'pgsql') {
        $this->markTestSkipped('CREATE INDEX CONCURRENTLY cannot run inside the test transaction; see the concurrency suite.');
    }

    $migration = require database_path('migrations/2026_12_22_000001_add_process_to_project_metric_tables.php');

    $migration->up();

    expect(Schema::hasColumns('project_metric_hours', ['process', 'active_minutes']))->toBeTrue()
        ->and(collect(Schema::getIndexes('project_metric_minutes'))->where('unique', true)->pluck('columns')->all())
        ->toContain(['deployment_id', 'process', 'replica', 'bucket'], ['deployment_id', 'replica', 'bucket']);
});
