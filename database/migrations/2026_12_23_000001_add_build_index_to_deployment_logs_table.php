<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The build lines of one deployment in log order, for `source=build`
 * (App\Enums\DeploymentLogSource). A live app keeps adding runtime lines to
 * its deployment's log, so without this index the newest build lines are
 * found only after reading every runtime line written since.
 *
 * Built CONCURRENTLY on PostgreSQL so ingest keeps writing meanwhile, which
 * cannot happen inside a transaction: hence `$withinTransaction = false`.
 * Safe to run again: a valid index is kept, and one that an interrupted
 * build left INVALID is dropped and built again.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEX = 'deployment_logs_build_idx';

    private const DEFINITION = '(deployment_id, sequence, id) WHERE NOT runtime AND process IS NULL';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            DB::statement('CREATE INDEX IF NOT EXISTS '.self::INDEX.' ON deployment_logs '.self::DEFINITION);

            return;
        }

        $valid = DB::scalar(
            'SELECT i.indisvalid FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid
             WHERE c.relname = ? AND c.relnamespace = current_schema()::regnamespace',
            [self::INDEX],
        );

        if ($valid === true) {
            return;
        }

        if ($valid === false) {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::INDEX);
        }

        DB::statement('CREATE INDEX CONCURRENTLY '.self::INDEX.' ON deployment_logs '.self::DEFINITION);
    }

    public function down(): void
    {
        $concurrently = DB::getDriverName() === 'pgsql' ? 'CONCURRENTLY' : '';

        DB::statement("DROP INDEX {$concurrently} IF EXISTS ".self::INDEX);
    }
};
