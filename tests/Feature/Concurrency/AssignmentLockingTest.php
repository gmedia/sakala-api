<?php

declare(strict_types=1);

use App\Actions\Assignment\CreateAssignmentAction;
use App\Actions\Assignment\LinkAssignmentProjectAction;
use App\Actions\Assignment\SubmitAssignmentAction;
use App\Data\Learn\AssignmentSettingsData;
use App\Enums\DeploymentStatus;
use App\Exceptions\Classroom\AssignmentProjectTakenException;
use App\Models\Assignment;
use App\Models\AssignmentSubmission;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

// Assignments under concurrent requests (ADR-026, slice A3), on PostgreSQL.
// A participant's link and submit take their enrollment row; adding an
// assignment takes the class row.

beforeEach(function (): void {
    concurrencyRequiresPostgres();

    $this->artisan('migrate:fresh');
    config(['sakala.learn.enabled' => true]);
    Notification::fake();

    $this->teacher = User::factory()->create();
    $this->host = learnHost($this->teacher);
    $this->classroom = learnClassroom($this->teacher, $this->host);
    $this->first = learnAssignment($this->teacher, $this->classroom, ['title' => 'Satu']);
    $this->second = learnAssignment($this->teacher, $this->classroom, ['title' => 'Dua']);

    $this->student = User::factory()->create();
    $seat = learnJoin($this->student, learnJoinToken($this->teacher, $this->classroom));
    $this->project = Project::factory()->inWorkspace($seat, $this->student)->create();
});

test('linking one project to two assignments at once: the second waits, then is refused', function (): void {
    $link = app(LinkAssignmentProjectAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => $link->handle($this->student, $this->first, $this->project->id),
        fn () => $link->handle($this->student, $this->second, $this->project->id),
    );

    expect(lockTimeoutTable($blocked))->toBe('classroom_enrollments')
        ->and(fn () => $link->handle($this->student, $this->second, $this->project->id))
        ->toThrow(AssignmentProjectTakenException::class)
        ->and(AssignmentSubmission::query()->sole()->assignment_id)->toBe($this->first->id);
});

test('two submissions at once leave one row and two audit entries', function (): void {
    app(LinkAssignmentProjectAction::class)->handle($this->student, $this->first, $this->project->id);
    learnDeployment($this->project, DeploymentStatus::Succeeded, 1);
    $submit = app(SubmitAssignmentAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => $submit->handle($this->student, $this->first),
        fn () => $submit->handle($this->student, $this->first),
    );
    $submit->handle($this->student, $this->first);

    expect(lockTimeoutTable($blocked))->toBe('classroom_enrollments')
        ->and(AssignmentSubmission::query()->count())->toBe(1)
        ->and(AssignmentSubmission::query()->sole()->submitted_at)->not->toBeNull()
        ->and(AuditEvent::query()->where('action', 'assignment.submitted')->count())->toBe(2);
});

test('two teachers adding an assignment at once get different positions', function (): void {
    $create = app(CreateAssignmentAction::class);
    $settings = new AssignmentSettingsData(['title' => 'Baru', 'due_at' => CarbonImmutable::now()->addWeek()]);

    $blocked = whileTransactionHoldsLocks(
        fn () => $create->handle($this->teacher, $this->classroom, $settings),
        fn () => $create->handle($this->teacher, $this->classroom, $settings),
    );
    $create->handle($this->teacher, $this->classroom, $settings);

    expect(lockTimeoutTable($blocked))->toBe('classrooms')
        ->and(Assignment::query()->orderBy('position')->pluck('position')->all())->toBe([1, 2, 3, 4]);
});

test('the assignment migration refuses to roll back while assignments exist, and rolls back and forward without them', function (): void {
    $path = 'database/migrations/2026_12_01_000001_create_assignments_tables.php';

    expect(fn () => $this->artisan('migrate:rollback', ['--path' => $path]))->toThrow(RuntimeException::class, '2 assignment(s) still exist');
    expect(Schema::hasTable('assignments'))->toBeTrue();

    Assignment::query()->delete();
    // Newest first: the snapshots (slice A6) reference assignments, and the
    // end-of-class migration (slice A5) adds a column to assignment_submissions.
    $this->artisan('migrate:rollback', ['--path' => 'database/migrations/2026_12_01_000003_create_assignment_snapshots_and_learn_survey.php'])->assertSuccessful();
    $this->artisan('migrate:rollback', ['--path' => 'database/migrations/2026_12_01_000002_add_classroom_lifecycle.php'])->assertSuccessful();
    $this->artisan('migrate:rollback', ['--path' => $path])->assertSuccessful();

    expect(Schema::hasTable('assignments'))->toBeFalse()
        ->and(Schema::hasTable('assignment_submissions'))->toBeFalse()
        ->and(Schema::hasTable('assignment_checks'))->toBeFalse();

    $this->artisan('migrate')->assertSuccessful();

    expect(Schema::hasTable('assignment_checks'))->toBeTrue();
});
