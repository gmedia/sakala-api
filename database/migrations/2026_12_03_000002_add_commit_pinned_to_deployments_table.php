<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `deployments.commit_pinned`: the deployment runs a commit someone chose
 * instead of the branch head of that moment (a chosen `commit_sha`, a
 * rollback, or a redeploy that kept such a deployment's commit), so it may
 * lack changes already on the branch. A monorepo push that only touches other
 * folders then deploys the project instead of being skipped
 * (CreatePushDeploymentsAction). Existing rows stay false: before this column
 * only rollbacks pinned a commit, and their `trigger` still says so.
 *
 * Adding a boolean with a constant default is a catalog change on
 * PostgreSQL 11 and later, without a table rewrite.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->limitLockWaits();

        Schema::table('deployments', function (Blueprint $table): void {
            $table->boolean('commit_pinned')->default(false)->after('commit_message');
        });
    }

    public function down(): void
    {
        $this->limitLockWaits();

        Schema::table('deployments', function (Blueprint $table): void {
            $table->dropColumn('commit_pinned');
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
