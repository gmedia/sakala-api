<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sakala Learn, the end of a class (ADR-026, slice A5).
 *
 * - `classrooms`: one column per step of `classrooms:sweep`, set when the
 *   step is done, so a repeated or overlapping run does nothing twice: the
 *   reminder 7 days before `ends_at`, the archive at `ends_at`, the purge
 *   reminders 14 and 3 days before `purge_at`, and the purge.
 * - `classroom_enrollments.removed_at`: when a teacher removed the
 *   participant (status `removed`); the sweep deletes the seat 14 days later.
 * - `assignment_submissions.project_moved_at`: the participant moved the
 *   linked project to their personal workspace, so the link was released and
 *   staff see "dipindahkan peserta".
 *
 * Only nullable columns and indexes on tables that are still small (the
 * feature is off in production), so the locks are short.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->limitLockWaits();

        Schema::table('classrooms', function (Blueprint $table): void {
            $table->timestampTz('end_reminded_at')->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->timestampTz('purge_reminded_14_days_at')->nullable();
            $table->timestampTz('purge_reminded_3_days_at')->nullable();
            $table->timestampTz('purged_at')->nullable();

            // The sweep finds classes by status and date.
            $table->index(['status', 'ends_at']);
            $table->index(['status', 'purge_at']);
        });

        Schema::table('classroom_enrollments', function (Blueprint $table): void {
            $table->timestampTz('removed_at')->nullable();

            // The sweep finds removed seats past their 14 days.
            $table->index(['status', 'removed_at']);
        });

        Schema::table('assignment_submissions', function (Blueprint $table): void {
            $table->timestampTz('project_moved_at')->nullable();
        });
    }

    public function down(): void
    {
        $this->limitLockWaits();

        // A `removed` enrollment means nothing without this slice, and an
        // archived or purged class would lose the record of which steps
        // already ran. Refuse instead of leaving either behind.
        $removed = DB::table('classroom_enrollments')->where('status', 'removed')->count();
        $ended = DB::table('classrooms')->whereIn('status', ['archived', 'purged'])->count();

        if ($removed > 0 || $ended > 0) {
            throw new RuntimeException(sprintf(
                'Cannot roll back the end of classes: %d removed enrollment(s) and %d archived or purged class(es) still exist. Delete those classes first (docs/LEARN.md).',
                $removed,
                $ended,
            ));
        }

        Schema::table('assignment_submissions', function (Blueprint $table): void {
            $table->dropColumn('project_moved_at');
        });

        Schema::table('classroom_enrollments', function (Blueprint $table): void {
            $table->dropIndex(['status', 'removed_at']);
            $table->dropColumn('removed_at');
        });

        Schema::table('classrooms', function (Blueprint $table): void {
            $table->dropIndex(['status', 'ends_at']);
            $table->dropIndex(['status', 'purge_at']);
            $table->dropColumn(['end_reminded_at', 'archived_at', 'purge_reminded_14_days_at', 'purge_reminded_3_days_at', 'purged_at']);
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
