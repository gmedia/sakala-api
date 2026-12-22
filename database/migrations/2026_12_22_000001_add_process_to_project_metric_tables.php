<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Metric rows per process, step 1 of 2: `process` (`web` or a worker's name)
 * on both metric tables with a unique index that includes it, and
 * `active_minutes` on the hourly one.
 *
 * The old unique key `(deployment_id, replica, bucket)` STAYS: containers of
 * the previous release run against this schema during a rollout or after a
 * rollback, and their upsert names exactly those columns as its conflict
 * target. While it is there, a worker's replica 0 cannot have a row next to
 * the web replica 0, so this release still drops worker samples
 * (WorkloadMetricsData::fromReport). The next release drops the old key and
 * starts storing them; docs/DATABASE.md#metrik-project has the sequence.
 *
 * Existing rows are all web rows and get that value from the column default,
 * without a table rewrite. The columns are added in short transactions that
 * give up after 5 seconds of waiting for the lock. The indexes are built
 * CONCURRENTLY on PostgreSQL so heartbeats keep writing meanwhile, which
 * cannot happen inside a transaction: hence `$withinTransaction = false`.
 *
 * Both directions are safe to run again after an interrupted run: columns that exist are skipped,
 * and an index that a killed build left INVALID is dropped and built again.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const MINUTES = 'project_metric_minutes';

    private const HOURS = 'project_metric_hours';

    /** @var array<string, string> Table => name of its new unique index. */
    private const INDEXES = [
        self::MINUTES => 'project_metric_minutes_process_unique',
        self::HOURS => 'project_metric_hours_process_unique',
    ];

    public function up(): void
    {
        foreach (array_keys(self::INDEXES) as $table) {
            $this->alter($table, function (Blueprint $blueprint) use ($table): void {
                if (! Schema::hasColumn($table, 'process')) {
                    $blueprint->string('process', 64)->default('web');
                }

                // Null: rolled up by a release that did not count them.
                if ($table === self::HOURS && ! Schema::hasColumn($table, 'active_minutes')) {
                    $blueprint->unsignedSmallInteger('active_minutes')->nullable();
                }
            });
        }

        foreach (self::INDEXES as $table => $index) {
            $this->createUniqueIndex($table, $index);
        }
    }

    public function down(): void
    {
        $concurrently = DB::getDriverName() === 'pgsql' ? 'CONCURRENTLY' : '';

        foreach (self::INDEXES as $table => $index) {
            DB::statement("DROP INDEX {$concurrently} IF EXISTS {$index}");

            $this->alter($table, function (Blueprint $blueprint) use ($table): void {
                $columns = array_values(array_filter(
                    ['process', 'active_minutes'],
                    static fn (string $column): bool => Schema::hasColumn($table, $column),
                ));

                if ($columns !== []) {
                    $blueprint->dropColumn($columns);
                }
            });
        }
    }

    /** One table per transaction, so a lock is never held while waiting for the other table's. */
    private function alter(string $table, Closure $change): void
    {
        DB::transaction(function () use ($table, $change): void {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement("SET LOCAL lock_timeout = '5s'");
            }

            Schema::table($table, $change);
        });
    }

    private function createUniqueIndex(string $table, string $index): void
    {
        $columns = '(deployment_id, process, replica, bucket)';

        if (DB::getDriverName() !== 'pgsql') {
            DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS {$index} ON {$table} {$columns}");

            return;
        }

        $valid = DB::scalar(
            'SELECT i.indisvalid FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid
             WHERE c.relname = ? AND c.relnamespace = current_schema()::regnamespace',
            [$index],
        );

        if ($valid === true) {
            return;
        }

        if ($valid === false) {
            DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$index}");
        }

        DB::statement("CREATE UNIQUE INDEX CONCURRENTLY {$index} ON {$table} {$columns}");
    }
};
