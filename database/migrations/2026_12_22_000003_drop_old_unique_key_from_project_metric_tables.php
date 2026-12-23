<?php

declare(strict_types=1);

use App\Models\ProjectProcess;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Metric rows per process, step 2 of 2: drop the unique key without `process`,
 * so a worker's replica 0 can have a row next to the web replica 0. Step 1 is
 * 2026_12_22_000002; its release upserts on the key with `process` and reads
 * web rows only, so its containers keep working on this schema.
 *
 * DO NOT ship this before the release of step 1 runs everywhere: the release
 * before it upserts on the key dropped here (docs/DATABASE.md#baris-per-proses).
 *
 * Run it before containers of its own release take heartbeats: worker rows do
 * not fit next to web rows while the key exists, and the heartbeat fails.
 *
 * On PostgreSQL the key is a constraint, which cannot be dropped
 * CONCURRENTLY; dropping it only touches the catalogue, under a lock that
 * gives up after 5 seconds of waiting.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const TABLES = ['project_metric_minutes', 'project_metric_hours'];

    private const COLUMNS = ['deployment_id', 'replica', 'bucket'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (DB::getDriverName() !== 'pgsql') {
                if (Schema::hasIndex($table, self::COLUMNS, 'unique')) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropUnique(self::COLUMNS));
                }

                continue;
            }

            $name = $this->keyName($table);

            $this->alter("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$name}");
            // Left without its constraint by an interrupted down().
            DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$name}");
        }
    }

    /**
     * Only for going back past the release of step 1, and only once no
     * container writes worker rows (docs/DATABASE.md#baris-per-proses has the
     * order). The worker rows go: the old key has no room for them, and the
     * release before step 1 would show them as web.
     */
    public function down(): void
    {
        foreach (self::TABLES as $table) {
            DB::table($table)->where('process', '!=', ProjectProcess::WEB_PROCESS)->delete();

            if (DB::getDriverName() !== 'pgsql') {
                if (! Schema::hasIndex($table, self::COLUMNS, 'unique')) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unique(self::COLUMNS));
                }

                continue;
            }

            $name = $this->keyName($table);

            // The constraint, not the index: a failed or interrupted build
            // leaves an index with the right columns that enforces nothing.
            if (DB::table('pg_constraint')->where('conname', $name)->whereRaw('conrelid = ?::regclass', [$table])->exists()) {
                continue;
            }

            DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$name}");
            DB::statement("CREATE UNIQUE INDEX CONCURRENTLY {$name} ON {$table} (deployment_id, replica, bucket)");
            $this->alter("ALTER TABLE {$table} ADD CONSTRAINT {$name} UNIQUE USING INDEX {$name}");
        }
    }

    /** The name Laravel gave the key in 2026_11_19_000005. */
    private function keyName(string $table): string
    {
        return $table.'_deployment_id_replica_bucket_unique';
    }

    private function alter(string $statement): void
    {
        DB::transaction(function () use ($statement): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement($statement);
        });
    }
};
