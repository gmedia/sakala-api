<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `deployments.serving_mode` (ServingMode): `files` when the agent served the
 * deployment's static site from its router without a container, otherwise
 * `container`. Filled from the DeployProject result (`serving`); every
 * existing deployment ran containers, so the default is right for all rows
 * and nothing is backfilled.
 *
 * A string column with a constant default is a catalog change on PostgreSQL
 * 11 and later, without a table rewrite.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->limitLockWaits();

        Schema::table('deployments', function (Blueprint $table): void {
            $table->string('serving_mode', 16)->default('container')->after('worker_containers');
        });
    }

    public function down(): void
    {
        $this->limitLockWaits();

        Schema::table('deployments', function (Blueprint $table): void {
            $table->dropColumn('serving_mode');
        });
    }

    /** See 2026_11_30_000002_create_classrooms_tables: give up after 5 seconds on PostgreSQL. */
    private function limitLockWaits(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }
    }
};
