<?php

declare(strict_types=1);

use App\Models\ProjectMetricHour;
use App\Models\ProjectMetricMinute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const METRIC_PROCESS_MIGRATION = 'database/migrations/2026_12_22_000001_add_process_to_project_metric_tables.php';

beforeEach(function (): void {
    concurrencyRequiresPostgres();

    $this->artisan('migrate:fresh');
});

/** @return array<string, bool> Unique index name => indisvalid, for the metric tables. */
function metricUniqueIndexes(): array
{
    return collect(DB::select(
        "SELECT i.indexrelid::regclass::text AS name, i.indisvalid AS valid FROM pg_index i
         WHERE i.indrelid IN ('project_metric_minutes'::regclass, 'project_metric_hours'::regclass)
           AND i.indisunique AND NOT i.indisprimary ORDER BY 1",
    ))->mapWithKeys(fn (object $row): array => [$row->name => (bool) $row->valid])->all();
}

const METRIC_UNIQUE_INDEXES = [
    'project_metric_hours_deployment_id_replica_bucket_unique' => true,
    'project_metric_hours_process_unique' => true,
    'project_metric_minutes_deployment_id_replica_bucket_unique' => true,
    'project_metric_minutes_process_unique' => true,
];

test('existing metric rows become web rows and the old unique key stays', function (): void {
    [, $deployment] = idleSleepProject(idleSleepNode());
    $migration = require base_path(METRIC_PROCESS_MIGRATION);

    metricMinuteRow($deployment, '2026-12-22 10:10:00');
    metricHourRow($deployment, '2026-12-22 10:00:00');
    $migration->down();

    expect(Schema::hasColumn('project_metric_minutes', 'process'))->toBeFalse()
        ->and(Schema::hasColumns('project_metric_hours', ['process', 'active_minutes']))->toBeFalse();

    $migration->up();

    expect(metricUniqueIndexes())->toBe(METRIC_UNIQUE_INDEXES)
        ->and(ProjectMetricMinute::query()->sole())->process->toBe('web')->sample_count->toBe(1)
        ->and(ProjectMetricHour::query()->sole())->process->toBe('web')->active_minutes->toBeNull();
});

test('a run interrupted while building an index completes on the next one', function (): void {
    DB::statement('DROP INDEX project_metric_hours_process_unique');
    DB::statement("UPDATE pg_index SET indisvalid = false WHERE indexrelid = 'project_metric_minutes_process_unique'::regclass");

    (require base_path(METRIC_PROCESS_MIGRATION))->up();

    expect(metricUniqueIndexes())->toBe(METRIC_UNIQUE_INDEXES);
});

test('a rollback interrupted between the two tables completes on the next one', function (): void {
    DB::statement('DROP INDEX project_metric_minutes_process_unique');
    DB::statement('ALTER TABLE project_metric_minutes DROP COLUMN process');

    (require base_path(METRIC_PROCESS_MIGRATION))->down();

    expect(Schema::hasColumn('project_metric_hours', 'process'))->toBeFalse()
        ->and(Schema::hasColumn('project_metric_hours', 'active_minutes'))->toBeFalse()
        ->and(metricUniqueIndexes())->toBe([
            'project_metric_hours_deployment_id_replica_bucket_unique' => true,
            'project_metric_minutes_deployment_id_replica_bucket_unique' => true,
        ]);
});
