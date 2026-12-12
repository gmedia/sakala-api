<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Inconclusive custom domain checks (ADR-024), where Sakala could not ask
 * DNS (`dns_error` only), never count toward failing a claim:
 *
 * - `dns_unknown_since`: the first of the claim's latest run of such checks,
 *   cleared by the next check that gets an answer. It pauses the failing
 *   clock of a verified domain and tells admins when the run lasts too long.
 * - `pending_paused_seconds`: the length of the runs a pending claim went
 *   through, added to its 72-hour window.
 *
 * A nullable column, and one with a constant default, are catalog changes
 * on PostgreSQL 11 and later, without a table rewrite. No index: only the admin list and the once-a-day
 * admin notice filter on it, over a table of at most a few claims per
 * workspace.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->limitLockWaits();

        Schema::table('project_domains', function (Blueprint $table): void {
            $table->timestampTz('dns_unknown_since')->nullable()->after('warned_at');
            $table->unsignedInteger('pending_paused_seconds')->default(0)->after('dns_unknown_since');
        });
    }

    public function down(): void
    {
        $this->limitLockWaits();

        Schema::table('project_domains', function (Blueprint $table): void {
            $table->dropColumn(['dns_unknown_since', 'pending_paused_seconds']);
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
