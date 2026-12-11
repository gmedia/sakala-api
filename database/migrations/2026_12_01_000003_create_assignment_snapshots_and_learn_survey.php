<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sakala Learn, pilot metrics (ADR-026, slice A6).
 *
 * - `assignment_snapshots`: one row per assignment per deadline, taken once
 *   `due_at` has passed (`assignments:snapshot`): how many active
 *   participants were in each derived status, the failure categories, and how
 *   many had handed in, late or not. Counts only: no enrollment, account,
 *   student number, or name. The class name and assignment title are copied,
 *   and every link is `nullOnDelete`, so a snapshot outlives its assignment,
 *   its class, and the host team (design sections 4 and 13).
 *   Unique on (assignment, due_at): a repeated or overlapping sweep inserts
 *   nothing twice, and a deadline moved later gets its own row. Below
 *   AssignmentSnapshot::MIN_PARTICIPANTS participants only the participant
 *   count is kept (`suppressed`): in a small class the counts name people.
 * - `classrooms.ended_by_admin_at`: an admin ended the class; its teachers
 *   cannot open it again by moving `ends_at`.
 * - `classroom_staff.teacher_since`: when the row became a teacher, so the
 *   survey goes only to teachers who taught before the class ended.
 * - `feedbacks`: the teacher survey at the end of a class is a feedback row
 *   of category `learn_pilot` with the class and two answers. A partial unique
 *   index keeps one per teacher per class.
 *
 * New table, nullable columns, and indexes on tables that are still small,
 * so the locks are short.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->limitLockWaits();

        Schema::create('assignment_snapshots', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('assignment_id')->nullable()->constrained('assignments')->nullOnDelete();
            $table->foreignUuid('classroom_id')->nullable()->constrained('classrooms')->nullOnDelete();
            $table->foreignUuid('host_workspace_id')->nullable()->constrained('workspaces')->nullOnDelete();
            // Copied when taken, so the row still says what it was about after
            // the class or the assignment is deleted.
            $table->string('classroom_name', 120);
            $table->string('assignment_title', 120);
            $table->timestampTz('due_at');
            $table->timestampTz('taken_at');
            $table->unsignedInteger('participants_count');
            // True below AssignmentSnapshot::MIN_PARTICIPANTS: the four
            // columns below are null, never stored.
            $table->boolean('suppressed');
            // AssignmentParticipantStatus value => participants, every case of
            // the enum at the time it was taken.
            $table->json('status_counts')->nullable();
            // DeploymentFailureCategory value => participants in `failed`,
            // only categories somebody hit.
            $table->json('failure_categories')->nullable();
            $table->unsignedInteger('submitted_count')->nullable();
            $table->unsignedInteger('late_count')->nullable();

            $table->unique(['assignment_id', 'due_at'], 'assignment_snapshots_assignment_due_unique');
            // A class's snapshots, and the admin filters.
            $table->index(['classroom_id', 'due_at']);
            $table->index(['host_workspace_id', 'due_at']);
            $table->index('due_at');
        });

        Schema::table('assignments', function (Blueprint $table): void {
            // The snapshot sweep looks for assignments past their due date.
            $table->index('due_at');
        });

        Schema::table('classrooms', function (Blueprint $table): void {
            $table->timestampTz('ended_by_admin_at')->nullable();
        });

        Schema::table('classroom_staff', function (Blueprint $table): void {
            $table->timestampTz('teacher_since')->nullable();
        });

        // Teachers so far have been teachers since their row was made: a role
        // change kept no time. Small table (the feature is off in production).
        DB::table('classroom_staff')->where('role', 'teacher')->update(['teacher_since' => DB::raw('created_at')]);

        Schema::table('feedbacks', function (Blueprint $table): void {
            $table->foreignUuid('classroom_id')->nullable()->constrained('classrooms')->nullOnDelete();
            // LearnSurveyReuse and LearnSurveyQuestionTrend; only for `learn_pilot`.
            $table->string('survey_reuse', 16)->nullable();
            $table->string('survey_question_trend', 16)->nullable();

            $table->index('classroom_id');
        });

        DB::statement("CREATE UNIQUE INDEX feedbacks_learn_pilot_unique
             ON feedbacks (user_id, classroom_id)
             WHERE category = 'learn_pilot'");
    }

    public function down(): void
    {
        $this->limitLockWaits();

        // Snapshots are the pilot's numbers, and survey answers cannot be
        // asked again: refuse instead of dropping them, like the earlier
        // Learn migrations, and say what is left.
        $snapshots = DB::table('assignment_snapshots')->count();
        $surveys = DB::table('feedbacks')->where('category', 'learn_pilot')->count();

        if ($snapshots > 0 || $surveys > 0) {
            throw new RuntimeException(sprintf(
                'Cannot roll back the Learn pilot metrics: %d assignment snapshot(s) and %d learn_pilot survey answer(s) still exist. Export them first, then delete them (docs/LEARN.md).',
                $snapshots,
                $surveys,
            ));
        }

        DB::statement('DROP INDEX IF EXISTS feedbacks_learn_pilot_unique');

        Schema::table('feedbacks', function (Blueprint $table): void {
            $table->dropIndex(['classroom_id']);
            $table->dropConstrainedForeignId('classroom_id');
            $table->dropColumn(['survey_reuse', 'survey_question_trend']);
        });

        Schema::table('assignments', function (Blueprint $table): void {
            $table->dropIndex(['due_at']);
        });

        Schema::table('classrooms', function (Blueprint $table): void {
            $table->dropColumn('ended_by_admin_at');
        });

        Schema::table('classroom_staff', function (Blueprint $table): void {
            $table->dropColumn('teacher_since');
        });

        Schema::dropIfExists('assignment_snapshots');
    }

    /** See 2026_11_30_000002_create_classrooms_tables: give up after 5 seconds on PostgreSQL. */
    private function limitLockWaits(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }
    }
};
