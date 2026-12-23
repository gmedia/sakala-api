<?php

declare(strict_types=1);

use App\Enums\AgentCommandType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What usage metering reads from existing tables (docs/USAGE_METERING.md):
 *
 * - `deployments.build_started_at` and `build_finished_at`, set by
 *   TransitionDeploymentAction. Null for deployments that never built or are
 *   from before this. Nullable without a default, so no table rewrite; the
 *   lock gives up after 5 seconds of waiting.
 * - a partial index on `agent_commands (claimed_at)` for RunJob commands, the
 *   job time of a day. Built CONCURRENTLY on PostgreSQL, so agents keep
 *   claiming meanwhile, which cannot happen inside a transaction.
 *
 * Both directions can run again after an interrupted run.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEX = 'agent_commands_run_job_claimed_at_index';

    private const COLUMNS = ['build_started_at', 'build_finished_at'];

    public function up(): void
    {
        $missing = array_filter(self::COLUMNS, static fn (string $column): bool => ! Schema::hasColumn('deployments', $column));

        if ($missing !== []) {
            $this->alterDeployments(function (Blueprint $table) use ($missing): void {
                foreach ($missing as $column) {
                    $table->timestampTz($column)->nullable();
                }
            });
        }

        $pgsql = DB::getDriverName() === 'pgsql';

        if ($pgsql && DB::scalar(
            'SELECT i.indisvalid FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid
             WHERE c.relname = ? AND c.relnamespace = current_schema()::regnamespace',
            [self::INDEX],
        ) === false) {
            // Left behind by a killed build.
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
        }

        DB::statement(sprintf(
            "CREATE INDEX %s IF NOT EXISTS %s ON agent_commands (claimed_at) WHERE type = '%s'",
            $pgsql ? 'CONCURRENTLY' : '',
            self::INDEX,
            AgentCommandType::RunJob->value,
        ));
    }

    public function down(): void
    {
        DB::statement(sprintf('DROP INDEX %s IF EXISTS %s', DB::getDriverName() === 'pgsql' ? 'CONCURRENTLY' : '', self::INDEX));

        $present = array_values(array_filter(self::COLUMNS, static fn (string $column): bool => Schema::hasColumn('deployments', $column)));

        if ($present !== []) {
            $this->alterDeployments(fn (Blueprint $table) => $table->dropColumn($present));
        }
    }

    private function alterDeployments(Closure $change): void
    {
        DB::transaction(function () use ($change): void {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement("SET LOCAL lock_timeout = '5s'");
            }

            Schema::table('deployments', $change);
        });
    }
};
