<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

/**
 * The runtime log migration commits its columns before it builds the
 * indexes, so an interrupted run must be safe to run again. The PostgreSQL
 * case with an INVALID index runs outside a transaction, in
 * tests/Feature/Concurrency/RuntimeLogMigrationRerunTest.php.
 */
test('running the runtime log migration again after its columns exist changes nothing', function (): void {
    if (DB::getDriverName() === 'pgsql') {
        $this->markTestSkipped('CREATE INDEX CONCURRENTLY cannot run inside the test transaction; see the concurrency suite.');
    }

    $migration = require database_path('migrations/2026_12_05_000001_add_runtime_columns_to_deployment_logs_table.php');

    $migration->up();

    expect(Schema::hasColumns('deployment_logs', ['project_id', 'runtime']))->toBeTrue()
        ->and(collect(Schema::getIndexes('deployment_logs'))->pluck('name')->all())
        ->toContain('deployment_logs_runtime_search_idx', 'deployment_logs_runtime_recorded_idx');
});
