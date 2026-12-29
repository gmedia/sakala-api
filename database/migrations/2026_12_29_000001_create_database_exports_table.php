<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Files an owner asked for with "Unduh isi database" (docs/DATABASE.md,
 * "Ekspor isi database"). A row outlives its database, workspace, and
 * requester, so an object that still exists is never without a record.
 *
 * `workspaces.database_exports_blocked_at` closes exports of a workspace from
 * the moment one of its projects is suspended until an admin lifts it, also
 * after the project itself is deleted. Workspaces with a suspended project
 * today start closed.
 *
 * `users.credentials_added_at`: when a session of the account last created a
 * way to confirm it; exports wait a day after it.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->limitLockWaits();

        // Before the foreign keys below lock agent_commands and databases: a
        // deploy or suspension reads workspaces first, then writes those.
        Schema::table('workspaces', function (Blueprint $table): void {
            $table->timestampTz('database_exports_blocked_at')->nullable();
        });

        DB::table('workspaces')
            ->whereIn('id', DB::table('projects')->select('workspace_id')->where('status', 'suspended')->whereNotNull('workspace_id'))
            ->update(['database_exports_blocked_at' => now()]);

        Schema::table('users', function (Blueprint $table): void {
            $table->timestampTz('credentials_added_at')->nullable();
        });

        Schema::create('database_exports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('database_id')->nullable()->constrained('databases')->nullOnDelete();
            $table->foreignUuid('workspace_id')->nullable()->constrained('workspaces')->nullOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('agent_command_id')->nullable()->constrained('agent_commands')->nullOnDelete();
            $table->string('status', 16);
            $table->string('object_key', 64)->unique();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->char('sha256', 64)->nullable();
            $table->string('error_code', 64)->nullable();
            $table->string('deletion_reason', 24)->nullable();
            // Set when the node claims it, cleared when it then says the dump
            // never ran: what the limits per 24 hours count.
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('ready_at')->nullable();
            $table->timestampTz('expires_at');
            $table->timestampTz('first_link_at')->nullable();
            $table->timestampTz('last_link_at')->nullable();
            $table->foreignId('last_link_by')->nullable()->constrained('users')->nullOnDelete();
            // The object is confirmed gone, not only asked to go.
            $table->timestampTz('object_deleted_at')->nullable();
            $table->timestampsTz();

            // The card of a database, and the limits.
            $table->index(['database_id', 'created_at']);
            $table->index(['workspace_id', 'created_at']);
            // The sweep: files past their time, and objects still to delete.
            $table->index(['status', 'expires_at']);
        });

        // One export at a time per workspace, whatever two requests race.
        DB::statement(
            "CREATE UNIQUE INDEX database_exports_workspace_id_open_unique
             ON database_exports (workspace_id)
             WHERE status IN ('queued', 'running')"
        );
    }

    public function down(): void
    {
        $this->limitLockWaits();

        Schema::table('workspaces', function (Blueprint $table): void {
            $table->dropColumn('database_exports_blocked_at');
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('credentials_added_at');
        });
        DB::statement('DROP INDEX IF EXISTS database_exports_workspace_id_open_unique');
        Schema::dropIfExists('database_exports');
    }

    /**
     * On PostgreSQL, gives up after 5 seconds instead of queueing every
     * request behind a long transaction on workspaces or users. Laravel runs
     * a PostgreSQL migration in a transaction, so SET LOCAL ends with it.
     */
    private function limitLockWaits(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }
    }
};
