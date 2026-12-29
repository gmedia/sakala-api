<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What closes "Unduh isi database" to someone (docs/DATABASE.md, "Ekspor isi
 * database"). Apart from the table of exports, whose foreign keys lock tables
 * that requests write in another order.
 *
 * - `workspaces.database_exports_blocked_at` closes exports of a workspace
 *   from the moment one of its projects is suspended until an admin lifts it,
 *   also after the project itself is deleted. Workspaces with a suspended
 *   project today start closed.
 * - `users.credentials_added_at`: when a session of the account last created a
 *   way to confirm it.
 * - `workspace_members.owner_since`: when another owner made the member one.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->limitLockWaits();

        Schema::table('workspaces', function (Blueprint $table): void {
            $table->timestampTz('database_exports_blocked_at')->nullable();
        });

        DB::table('workspaces')
            ->whereIn('id', DB::table('projects')->select('workspace_id')->where('status', 'suspended')->whereNotNull('workspace_id'))
            ->update(['database_exports_blocked_at' => now()]);

        Schema::table('users', function (Blueprint $table): void {
            $table->timestampTz('credentials_added_at')->nullable();
        });

        Schema::table('workspace_members', function (Blueprint $table): void {
            $table->timestampTz('owner_since')->nullable();
        });
    }

    public function down(): void
    {
        $this->limitLockWaits();

        foreach (['workspaces' => 'database_exports_blocked_at', 'users' => 'credentials_added_at', 'workspace_members' => 'owner_since'] as $table => $column) {
            Schema::table($table, function (Blueprint $table) use ($column): void {
                $table->dropColumn($column);
            });
        }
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
