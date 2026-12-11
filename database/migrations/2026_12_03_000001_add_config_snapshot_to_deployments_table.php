<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `config_snapshot`: DeploymentConfigSnapshot::forProject() when the
 * deployment was created, the parts behind `config_fingerprint`, so
 * `pending_changes` can name what a redeploy would apply. Variables and
 * processes as project-bound HMACs, never a variable's value. Null for
 * existing rows: their projects show the plain redeploy notice until the next
 * deployment.
 *
 * Nullable without a default, so no backfill and no rewrite of a populated
 * table. Never queried, so not indexed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            $table->json('config_snapshot')->nullable()->after('config_fingerprint');
        });
    }

    public function down(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            $table->dropColumn('config_snapshot');
        });
    }
};
