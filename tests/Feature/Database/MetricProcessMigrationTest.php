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
 * What a container of the release of step 1 writes, against the schema without
 * the old unique key: during a rollout, and after a rollback. Its statement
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
            'process' => 'web',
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
        ['deployment_id', 'process', 'replica', 'bucket'],
    );
}

test('the previous release writes web rows next to worker rows', function (): void {
    [, $deployment] = idleSleepProject(idleSleepNode());
    $hour = CarbonImmutable::parse('2026-12-22 10:00:00', 'UTC');

    metricMinuteRow($deployment, $hour, ['process' => 'queue']);
    metricMinuteRow($deployment, $hour);
    metricHourRow($deployment, $hour, ['process' => 'queue']);
    previousReleaseMetricUpsert('project_metric_minutes', $deployment, $hour);
    previousReleaseMetricUpsert('project_metric_hours', $deployment, $hour, ['restarts' => 0, 'active_minutes' => 2]);

    foreach ([ProjectMetricMinute::query(), ProjectMetricHour::query()] as $rows) {
        expect($rows->clone()->where('process', 'web')->sole()->sample_count)->toBe(2)
            ->and($rows->clone()->where('process', 'queue')->sole()->cpu_percent_max)->toBe(10.0);
    }
});

test('rolling the migration back removes worker rows and restores the old key', function (): void {
    if (DB::getDriverName() === 'pgsql') {
        $this->markTestSkipped('CREATE INDEX CONCURRENTLY cannot run inside the test transaction; see the concurrency suite.');
    }

    [, $deployment] = idleSleepProject(idleSleepNode());
    metricMinuteRow($deployment, '2026-12-22 10:00:00');
    metricMinuteRow($deployment, '2026-12-22 10:00:00', ['process' => 'queue']);
    $migration = require database_path('migrations/2026_12_22_000003_drop_old_unique_key_from_project_metric_tables.php');

    $migration->down();

    expect(ProjectMetricMinute::query()->pluck('process')->all())->toBe(['web'])
        ->and(Schema::hasIndex('project_metric_minutes', ['deployment_id', 'replica', 'bucket'], 'unique'))->toBeTrue();

    $migration->up();
    $migration->up();

    expect(Schema::hasIndex('project_metric_minutes', ['deployment_id', 'replica', 'bucket'], 'unique'))->toBeFalse();
});

test('running the migration again after its columns exist changes nothing', function (): void {
    if (DB::getDriverName() === 'pgsql') {
        $this->markTestSkipped('CREATE INDEX CONCURRENTLY cannot run inside the test transaction; see the concurrency suite.');
    }

    $migration = require database_path('migrations/2026_12_22_000002_add_process_to_project_metric_tables.php');

    $migration->up();

    expect(Schema::hasColumns('project_metric_hours', ['process', 'active_minutes']))->toBeTrue()
        ->and(collect(Schema::getIndexes('project_metric_minutes'))->where('unique', true)->where('primary', false)->pluck('columns')->values()->all())
        ->toBe([['deployment_id', 'process', 'replica', 'bucket']]);
});
