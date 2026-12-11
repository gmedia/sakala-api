<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    concurrencyRequiresPostgres();

    $this->artisan('migrate:fresh');
});

const RUNTIME_LOG_MIGRATION = '2026_12_05_000001_add_runtime_columns_to_deployment_logs_table';

/** @return array<string, bool> Index name => indisvalid, for the runtime log indexes. */
function runtimeLogIndexValidity(): array
{
    return collect(DB::select(
        "SELECT c.relname AS name, i.indisvalid AS valid FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid
         WHERE c.relname IN ('deployment_logs_runtime_search_idx', 'deployment_logs_runtime_recorded_idx')",
    ))->mapWithKeys(fn (object $row): array => [$row->name => (bool) $row->valid])->all();
}

test('a run interrupted after the columns, with an INVALID index left behind, completes on the next migrate', function (): void {
    // What a killed CONCURRENTLY build leaves: the columns committed, one
    // index INVALID, the other missing, and no migration record.
    DB::table('migrations')->where('migration', RUNTIME_LOG_MIGRATION)->delete();
    DB::statement('DROP INDEX deployment_logs_runtime_recorded_idx');
    DB::statement("UPDATE pg_index SET indisvalid = false WHERE indexrelid = 'deployment_logs_runtime_search_idx'::regclass");

    expect(runtimeLogIndexValidity())->toBe(['deployment_logs_runtime_search_idx' => false]);

    $this->artisan('migrate')->assertSuccessful();

    expect(runtimeLogIndexValidity())->toEqualCanonicalizing([
        'deployment_logs_runtime_search_idx' => true,
        'deployment_logs_runtime_recorded_idx' => true,
    ])->and(Schema::hasColumns('deployment_logs', ['project_id', 'runtime']))->toBeTrue()
        ->and(DB::table('migrations')->where('migration', RUNTIME_LOG_MIGRATION)->exists())->toBeTrue();
});

test('running it again on a complete schema keeps the valid indexes', function (): void {
    $before = DB::select("SELECT indexrelid FROM pg_index WHERE indexrelid = 'deployment_logs_runtime_search_idx'::regclass");
    DB::table('migrations')->where('migration', RUNTIME_LOG_MIGRATION)->delete();

    $this->artisan('migrate')->assertSuccessful();

    $after = DB::select("SELECT indexrelid FROM pg_index WHERE indexrelid = 'deployment_logs_runtime_search_idx'::regclass");
    expect($after)->toEqual($before);
});
