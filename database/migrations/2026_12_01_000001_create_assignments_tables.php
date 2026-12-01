<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sakala Learn, assignments (ADR-026, slice A3).
 *
 * - `assignments`: what a class asks for: a title, a plain-text description,
 *   an optional GitHub template, the path that must answer 2xx, a due date,
 *   and whether late submissions are taken. Ordered by `position`.
 * - `assignment_submissions`: one row per assignment per participant
 *   (unique), holding the project linked to it and, once the participant
 *   presses "Kumpulkan", the deployment, commit, time, and lateness. A
 *   project is linked to one assignment at most (unique, NULLs distinct).
 * - `assignment_checks`: results of GET <project URL><check_path>, after a
 *   deployment succeeds or when staff check again; the 20 newest per
 *   submission are kept. Append-only, so a bigint key.
 *
 * No column holds a grade, a score, or a grading comment (design section 4).
 * The tables are new and empty, so the migration takes no lock on existing
 * rows beyond the foreign keys' short ones.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->limitLockWaits();

        Schema::create('assignments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('classroom_id')->constrained('classrooms')->cascadeOnDelete();
            $table->string('title', 120);
            // Plain text, shown as text; up to 2,000 characters.
            $table->text('description')->nullable();
            // `owner/repo` on GitHub, or null without a template.
            $table->string('template_repository', 140)->nullable();
            $table->string('check_path', 200);
            $table->timestampTz('due_at');
            $table->boolean('allows_late')->default(true);
            $table->unsignedSmallInteger('position');
            $table->timestampsTz();

            // A class's assignments in their order.
            $table->index(['classroom_id', 'position']);
        });

        Schema::create('assignment_submissions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('assignment_id')->constrained('assignments')->cascadeOnDelete();
            $table->foreignUuid('enrollment_id')->constrained('classroom_enrollments')->cascadeOnDelete();
            // A project linked to one assignment at most. A purged project
            // leaves the row unlinked.
            $table->foreignUuid('project_id')->nullable()->unique()->constrained('projects')->nullOnDelete();
            $table->timestampTz('submitted_at')->nullable();
            $table->foreignUuid('submitted_deployment_id')->nullable()->constrained('deployments')->nullOnDelete();
            $table->string('submitted_commit_sha', 64)->nullable();
            $table->boolean('late')->nullable();
            $table->timestampsTz();

            $table->unique(['assignment_id', 'enrollment_id']);
            // A participant's submissions across the assignments of a class.
            $table->index('enrollment_id');
            // PostgreSQL does not index a foreign key by itself: deleting or
            // purging a deployment looks up the submissions naming it.
            $table->index('submitted_deployment_id');
        });

        Schema::create('assignment_checks', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('submission_id')->constrained('assignment_submissions')->cascadeOnDelete();
            $table->foreignUuid('deployment_id')->nullable()->constrained('deployments')->nullOnDelete();
            $table->string('trigger', 16);
            $table->string('result', 16);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->timestampTz('checked_at');

            // The newest checks of a submission, and pruning past 20.
            $table->index(['submission_id', 'id']);
            // The newest check of a deployment (AssignmentProgress), and the
            // foreign key lookup when a deployment is deleted or purged.
            $table->index(['deployment_id', 'submission_id']);
        });
    }

    public function down(): void
    {
        $this->limitLockWaits();

        // Dropping the tables would silently lose what participants linked and
        // submitted. Refuse instead, like the earlier Learn migrations, and say
        // what is left.
        $assignments = DB::table('assignments')->count();

        if ($assignments > 0) {
            throw new RuntimeException(sprintf(
                'Cannot roll back assignments: %d assignment(s) still exist. Delete them first (DELETE app/assignments/{id}, docs/LEARN.md).',
                $assignments,
            ));
        }

        Schema::dropIfExists('assignment_checks');
        Schema::dropIfExists('assignment_submissions');
        Schema::dropIfExists('assignments');
    }

    /** See 2026_11_30_000002_create_classrooms_tables: give up after 5 seconds on PostgreSQL. */
    private function limitLockWaits(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }
    }
};
