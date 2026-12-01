<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sakala Learn, first slice (ADR-026).
 *
 * - `classrooms`: a class on a team workspace (the host). The class link is
 *   a hash on the row (unique) plus the token encrypted with APP_KEY, so one
 *   link per class, and replacing it kills the old one.
 * - `classroom_staff`: teachers and mentors, one row per person per class.
 * - `classroom_enrollments`: participants. A partial unique index keeps an
 *   account active once per class; `seat_workspace_id` (unique) links the
 *   enrollment to its class seat workspace (`workspaces.type = class_seat`).
 * - `limit_profiles`: the host fields. `max_classrooms` and
 *   `max_classroom_participants` are enforced now; the class seat profile is
 *   attached to every new seat; the two aggregate class limits are stored for
 *   the release that enforces them.
 *
 * No existing row changes: the new columns are nullable and the new tables are
 * empty, so the migration only takes short locks on `limit_profiles`.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->limitLockWaits();

        Schema::table('limit_profiles', function (Blueprint $table): void {
            $table->unsignedInteger('max_classrooms')->nullable();
            $table->unsignedInteger('max_classroom_participants')->nullable();
            // A profile deleted from under a host leaves new seats on the class
            // seat defaults; seats already using it keep it (workspaces RESTRICT).
            $table->foreignUuid('classroom_seat_limit_profile_id')->nullable()->constrained('limit_profiles')->nullOnDelete();
            $table->unsignedInteger('max_classroom_active_containers')->nullable();
            $table->unsignedInteger('max_classroom_builds_per_hour')->nullable();
        });

        Schema::create('classrooms', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // A host with classes cannot be deleted from under them.
            $table->foreignUuid('host_workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->string('name', 120);
            $table->string('status', 16);
            $table->timestampTz('ends_at');
            $table->unsignedSmallInteger('archive_days');
            // Set when the class ends (later release): ends_at + archive_days.
            $table->timestampTz('purge_at')->nullable();
            $table->boolean('asks_student_number')->default(false);
            // SHA-256 of the class link token, for the lookup, and the token
            // itself encrypted with APP_KEY, so the teacher can copy it again.
            $table->string('join_token_hash', 64)->nullable()->unique();
            $table->text('join_token_encrypted')->nullable();
            $table->timestampTz('join_expires_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            // The host's class list and its `max_classrooms` count.
            $table->index(['host_workspace_id', 'status']);
        });

        Schema::create('classroom_staff', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('classroom_id')->constrained('classrooms')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role', 16);
            $table->timestampsTz();

            $table->unique(['classroom_id', 'user_id']);
            // The classes a person teaches or mentors.
            $table->index('user_id');
        });

        Schema::create('classroom_enrollments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('classroom_id')->constrained('classrooms')->cascadeOnDelete();
            // Null once the account is deleted; the row keeps the class count honest.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('seat_workspace_id')->nullable()->unique()->constrained('workspaces')->nullOnDelete();
            $table->string('status', 16);
            $table->string('source', 16);
            $table->string('student_number', 32)->nullable();
            $table->timestampTz('joined_at')->nullable();
            $table->timestampsTz();

            // The participant count of a class, and an account's classes.
            $table->index(['classroom_id', 'status']);
            $table->index('user_id');
        });

        DB::statement("CREATE UNIQUE INDEX classroom_enrollments_active_user_unique
             ON classroom_enrollments (classroom_id, user_id)
             WHERE status = 'active'");
    }

    public function down(): void
    {
        $this->limitLockWaits();

        // Class seats and profiles attached by a class have no meaning without
        // this feature, and the enum values they hold would no longer exist.
        // Refuse instead of leaving them behind; delete the classes first.
        $seats = DB::table('workspaces')->where('type', 'class_seat')->count();
        $sources = DB::table('workspaces')->where('limit_profile_source', 'classroom')->count();

        if ($seats > 0 || $sources > 0) {
            throw new RuntimeException(sprintf(
                'Cannot roll back Sakala Learn: %d class seat workspace(s) and %d workspace(s) with a classroom limit profile source still exist. Delete the classes and their seats first (docs/LEARN.md).',
                $seats,
                $sources,
            ));
        }

        DB::statement('DROP INDEX IF EXISTS classroom_enrollments_active_user_unique');
        Schema::dropIfExists('classroom_enrollments');
        Schema::dropIfExists('classroom_staff');
        Schema::dropIfExists('classrooms');

        Schema::table('limit_profiles', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('classroom_seat_limit_profile_id');
            $table->dropColumn(['max_classrooms', 'max_classroom_participants', 'max_classroom_active_containers', 'max_classroom_builds_per_hour']);
        });
    }

    /**
     * On PostgreSQL, gives up after 5 seconds instead of queueing every
     * request behind a long transaction on limit_profiles. Laravel runs a
     * PostgreSQL migration in a transaction, so SET LOCAL ends with it.
     */
    private function limitLockWaits(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }
    }
};
