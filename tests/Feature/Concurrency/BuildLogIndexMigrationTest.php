<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

const BUILD_LOG_INDEX_MIGRATION = 'database/migrations/2026_12_23_000001_add_build_index_to_deployment_logs_table.php';

beforeEach(function (): void {
    concurrencyRequiresPostgres();

    $this->artisan('migrate:fresh');
});

/** Whether deployment_logs_build_idx is valid; null when it does not exist. */
function buildLogIndexValidity(): ?bool
{
    return DB::scalar("SELECT indisvalid FROM pg_index WHERE indexrelid = to_regclass('deployment_logs_build_idx')");
}

test('the build log index goes and comes back, and a complete one is kept', function (): void {
    $migration = require base_path(BUILD_LOG_INDEX_MIGRATION);
    expect(buildLogIndexValidity())->toBeTrue();

    $migration->down();
    expect(buildLogIndexValidity())->toBeNull();

    $migration->up();
    $oid = DB::scalar("SELECT 'deployment_logs_build_idx'::regclass::oid");
    $migration->up();

    expect(buildLogIndexValidity())->toBeTrue()
        ->and(DB::scalar("SELECT 'deployment_logs_build_idx'::regclass::oid"))->toBe($oid);
});

test('an index that an interrupted build left INVALID is built again', function (): void {
    DB::statement("UPDATE pg_index SET indisvalid = false WHERE indexrelid = 'deployment_logs_build_idx'::regclass");
    expect(buildLogIndexValidity())->toBeFalse();

    (require base_path(BUILD_LOG_INDEX_MIGRATION))->up();

    expect(buildLogIndexValidity())->toBeTrue();
});
