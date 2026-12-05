<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Runtime log search: which project a log line belongs to and whether it is
 * a runtime line (what a running container printed, shipped by the agent's
 * follower with the `[runtime] ` prefix).
 *
 * `project_id` has no foreign key: deleting a deployment already deletes its
 * lines through `deployment_id`. Existing rows are not backfilled; they keep
 * `project_id = null` and `runtime = false`, are never searched, and expire
 * under the old rule. Both columns are added without a table rewrite
 * (nullable, and a constant default), inside a short transaction that gives
 * up after 5 seconds of waiting for the lock. The two partial indexes are
 * built CONCURRENTLY on PostgreSQL so ingest keeps writing meanwhile, which
 * cannot happen inside a transaction: hence `$withinTransaction = false`.
 *
 * Safe to run again after an interrupted run: the column step commits on its
 * own, so a rerun skips columns that exist, and an index that a killed or
 * cancelled CONCURRENTLY build left INVALID is dropped and built again.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /** Search path: one project's runtime lines, newest first. */
    private const SEARCH_INDEX = 'deployment_logs_runtime_search_idx';

    /** Prune path: runtime lines older than the retention, oldest first. */
    private const RECORDED_INDEX = 'deployment_logs_runtime_recorded_idx';

    public function up(): void
    {
        DB::transaction(function (): void {
            $this->limitLockWaits();

            Schema::table('deployment_logs', function (Blueprint $table): void {
                if (! Schema::hasColumn('deployment_logs', 'project_id')) {
                    $table->uuid('project_id')->nullable();
                }

                if (! Schema::hasColumn('deployment_logs', 'runtime')) {
                    $table->boolean('runtime')->default(false);
                }
            });
        });

        $this->createIndex(self::SEARCH_INDEX, '(project_id, recorded_at DESC, id DESC) WHERE runtime');
        $this->createIndex(self::RECORDED_INDEX, '(recorded_at) WHERE runtime');
    }

    public function down(): void
    {
        $concurrently = $this->concurrently();

        DB::statement("DROP INDEX {$concurrently} IF EXISTS ".self::SEARCH_INDEX);
        DB::statement("DROP INDEX {$concurrently} IF EXISTS ".self::RECORDED_INDEX);

        DB::transaction(function (): void {
            $this->limitLockWaits();

            Schema::table('deployment_logs', function (Blueprint $table): void {
                $table->dropColumn(['project_id', 'runtime']);
            });
        });
    }

    /**
     * Build a partial index on deployment_logs once. On PostgreSQL a valid
     * index is kept, an INVALID one (left by an interrupted CONCURRENTLY
     * build) is dropped first, and the build does not block writes.
     */
    private function createIndex(string $name, string $definition): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            DB::statement("CREATE INDEX IF NOT EXISTS {$name} ON deployment_logs {$definition}");

            return;
        }

        $valid = DB::scalar(
            'SELECT i.indisvalid FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid
             WHERE c.relname = ? AND c.relnamespace = current_schema()::regnamespace',
            [$name],
        );

        if ($valid === true) {
            return;
        }

        if ($valid === false) {
            DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$name}");
        }

        DB::statement("CREATE INDEX CONCURRENTLY {$name} ON deployment_logs {$definition}");
    }

    /** Only PostgreSQL builds an index without blocking writes; SQLite (tests) has no such keyword. */
    private function concurrently(): string
    {
        return DB::getDriverName() === 'pgsql' ? 'CONCURRENTLY' : '';
    }

    /** See 2026_11_30_000002_create_classrooms_tables: give up after 5 seconds on PostgreSQL. */
    private function limitLockWaits(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }
    }
};
