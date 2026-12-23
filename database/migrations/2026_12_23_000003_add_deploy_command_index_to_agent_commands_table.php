<?php

declare(strict_types=1);

use App\Enums\AgentCommandType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Finds the DeployProject command of a deployment, which every heartbeat with
 * worker samples does. `(deployment_id, status)` finds all commands of the
 * deployment, and one that lives long collects a sleep, a wake, and a restart
 * each time. Built CONCURRENTLY on PostgreSQL, so agents keep working
 * meanwhile, which cannot happen inside a transaction. Both directions can run
 * again after an interrupted run.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEX = 'agent_commands_deploy_deployment_id_index';

    public function up(): void
    {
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
            "CREATE INDEX %s IF NOT EXISTS %s ON agent_commands (deployment_id) WHERE type = '%s'",
            $pgsql ? 'CONCURRENTLY' : '',
            self::INDEX,
            AgentCommandType::DeployProject->value,
        ));
    }

    public function down(): void
    {
        DB::statement(sprintf('DROP INDEX %s IF EXISTS %s', DB::getDriverName() === 'pgsql' ? 'CONCURRENTLY' : '', self::INDEX));
    }
};
