<?php

declare(strict_types=1);

use App\Actions\Assignment\LinkAssignmentProjectAction;
use App\Actions\Assignment\SubmitAssignmentAction;
use App\Actions\Classroom\AddClassroomStaffAction;
use App\Actions\Classroom\EndClassroomAction;
use App\Actions\Classroom\JoinClassroomAction;
use App\Actions\Classroom\RemoveClassroomParticipantAction;
use App\Actions\Deployment\CreateDeploymentAction;
use App\Actions\Project\DeleteProjectAction;
use App\Actions\Project\MoveProjectToWorkspaceAction;
use App\Data\Deployment\CreateDeploymentData;
use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\ClassroomStaffRole;
use App\Enums\ClassroomStatus;
use App\Enums\DeploymentStatus;
use App\Enums\ProjectMoveBlockReason;
use App\Enums\WorkspaceRole;
use App\Exceptions\Classroom\AssignmentProjectInvalidException;
use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Exceptions\Classroom\ProjectMoveBlockedException;
use App\Exceptions\Classroom\ProjectMovedException;
use App\Models\AssignmentSubmission;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\ClassroomStaff;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Learn\ClassroomLifecycle;
use App\Services\Learn\ClassSeatEraser;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

// The end of a class under concurrent requests (ADR-026, slice A5), on
// PostgreSQL. Lock order: users, workspaces, classrooms, limit_profiles,
// projects; enrollment rows after classrooms; a moving project also locks
// its attached database, bucket, and Valkey store between the workspaces
// and the project, as attaching does.

beforeEach(function (): void {
    concurrencyRequiresPostgres();

    $this->artisan('migrate:fresh');
    config(['sakala.learn.enabled' => true]);
    Notification::fake();
    Queue::fake();
    Http::fake();

    $this->teacher = User::factory()->create();
    $this->host = learnHost($this->teacher);
    $this->classroom = learnClassroom($this->teacher, $this->host);
    $this->token = learnJoinToken($this->teacher, $this->classroom);

    $this->participant = User::factory()->create();
    $this->seat = learnJoin($this->participant, $this->token);
    $this->enrollment = ClassroomEnrollment::query()->where('user_id', $this->participant->id)->sole();
    $this->personal = Workspace::query()->where('personal_user_id', $this->participant->id)->sole();
    $this->project = learnRunningProject($this->seat, $this->participant);
    $this->assignment = learnAssignment($this->teacher, $this->classroom);
    app(LinkAssignmentProjectAction::class)->handle($this->participant, $this->assignment, $this->project->id);
});

/**
 * Runs $holdLocks in an open transaction on the default connection, then
 * $other on a second session with a short lock_timeout, which must finish
 * without waiting on anything A holds; then commits A.
 */
function whileTransactionRunsWithoutBlocking(Closure $holdLocks, Closure $other): void
{
    $secondary = 'pgsql_secondary';
    config(["database.connections.{$secondary}" => config('database.connections.'.DB::getDefaultConnection())]);
    DB::purge($secondary);
    $default = DB::getDefaultConnection();

    DB::beginTransaction();

    try {
        $holdLocks();
        DB::connection($secondary)->statement('SET lock_timeout = 250');

        try {
            DB::setDefaultConnection($secondary);
            $other();
        } finally {
            DB::setDefaultConnection($default);
        }

        DB::commit();
    } catch (Throwable $exception) {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        throw $exception;
    } finally {
        DB::purge($secondary);
    }
}

function deployNow(Project $project, User $user, string $sha): Deployment
{
    return app(CreateDeploymentAction::class)->handle($project, $user, new CreateDeploymentData(branch: 'main', commit_sha: $sha));
}

test('a move holding the workspaces makes a deployment wait, which is then refused as moved, never counted against an unlocked workspace', function (): void {
    $move = app(MoveProjectToWorkspaceAction::class);
    $stale = Project::query()->findOrFail($this->project->id);

    $blocked = whileTransactionHoldsLocks(
        fn () => $move->handle($this->participant, $this->project),
        fn () => deployNow($stale, $this->participant, str_repeat('a', 40)),
    );

    expect(lockTimeoutTable($blocked))->toBe('workspaces')
        ->and(fn () => deployNow($stale, $this->participant, str_repeat('a', 40)))->toThrow(ProjectMovedException::class)
        ->and($this->project->refresh()->workspace_id)->toBe($this->personal->id);

    // Read again, the deployment counts against the personal workspace.
    deployNow($this->project, $this->participant, str_repeat('a', 40));
});

test('a deployment holding the seat makes a move wait, which is then blocked while it runs', function (): void {
    $move = app(MoveProjectToWorkspaceAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => deployNow($this->project, $this->participant, str_repeat('b', 40)),
        fn () => $move->handle($this->participant, $this->project),
    );

    expect(lockTimeoutTable($blocked))->toBe('workspaces');

    try {
        $move->handle($this->participant, $this->project);
        $this->fail('The move should be blocked while the deployment runs.');
    } catch (ProjectMoveBlockedException $exception) {
        expect($exception->reason)->toBe(ProjectMoveBlockReason::DeploymentInProgress);
    }

    expect($this->project->refresh()->workspace_id)->toBe($this->seat->id);
});

test('ending a class makes a join wait on the class row, then refuses it', function (): void {
    $newcomer = User::factory()->create();
    $join = app(JoinClassroomAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => app(EndClassroomAction::class)->handle($this->teacher, $this->classroom),
        fn () => $join->handle($newcomer, $this->token, null),
    );

    expect(lockTimeoutTable($blocked))->toBe('classrooms')
        ->and(fn () => $join->handle($newcomer, $this->token, null))->toThrow(ClassroomArchivedException::class)
        ->and(ClassroomEnrollment::query()->where('user_id', $newcomer->id)->exists())->toBeFalse();
});

test('a join holding the class row makes the end wait; the new seat is then archived with the rest', function (): void {
    $newcomer = User::factory()->create();

    $blocked = whileTransactionHoldsLocks(
        fn () => app(JoinClassroomAction::class)->handle($newcomer, $this->token, null),
        fn () => app(ClassroomLifecycle::class)->archive($this->classroom->id, $this->teacher, early: true),
    );

    expect(lockTimeoutTable($blocked))->toBe('classrooms');

    app(EndClassroomAction::class)->handle($this->teacher, $this->classroom);

    expect($this->classroom->refresh()->status)->toBe(ClassroomStatus::Archived)
        ->and(ClassroomEnrollment::query()->where('user_id', $newcomer->id)->value('status'))->toBe(ClassroomEnrollmentStatus::Active);
});

test('ending a class makes a deployment from a seat wait on the class row, then refuses it', function (): void {
    $blocked = whileTransactionHoldsLocks(
        fn () => app(EndClassroomAction::class)->handle($this->teacher, $this->classroom),
        fn () => deployNow($this->project, $this->participant, str_repeat('c', 40)),
    );

    expect(lockTimeoutTable($blocked))->toBe('classrooms')
        ->and(fn () => deployNow($this->project, $this->participant, str_repeat('c', 40)))->toThrow(ClassroomArchivedException::class)
        ->and(Deployment::query()->where('commit_sha', str_repeat('c', 40))->exists())->toBeFalse();
});

test('a deployment holding the class row makes the end wait; the class then ends with the deployment kept', function (): void {
    $blocked = whileTransactionHoldsLocks(
        fn () => deployNow($this->project, $this->participant, str_repeat('d', 40)),
        fn () => app(ClassroomLifecycle::class)->archive($this->classroom->id, $this->teacher, early: true),
    );

    expect(lockTimeoutTable($blocked))->toBe('classrooms');

    app(EndClassroomAction::class)->handle($this->teacher, $this->classroom);

    expect($this->classroom->refresh()->status)->toBe(ClassroomStatus::Archived)
        ->and(Deployment::query()->where('commit_sha', str_repeat('d', 40))->exists())->toBeTrue();
});

test('the end of a class and a submission in flight do not wait on each other', function (): void {
    learnDeployment($this->project, DeploymentStatus::Succeeded, 2);

    // The submission holds the participant's enrollment; the end holds the
    // class and the seat's projects. Neither touches the other's rows.
    whileTransactionRunsWithoutBlocking(
        fn () => app(SubmitAssignmentAction::class)->handle($this->participant, $this->assignment),
        fn () => app(ClassroomLifecycle::class)->archive($this->classroom->id, $this->teacher, early: true),
    );

    expect($this->classroom->refresh()->status)->toBe(ClassroomStatus::Archived)
        ->and(AssignmentSubmission::query()->sole()->submitted_at)->not->toBeNull()
        ->and(fn () => app(SubmitAssignmentAction::class)->handle($this->participant, $this->assignment))->toThrow(ClassroomArchivedException::class);
});

test('removing a participant makes their submission wait on the enrollment, which is then refused', function (): void {
    learnDeployment($this->project, DeploymentStatus::Succeeded, 2);
    $submit = app(SubmitAssignmentAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => app(RemoveClassroomParticipantAction::class)->handle($this->teacher, $this->classroom, $this->enrollment),
        fn () => $submit->handle($this->participant, $this->assignment),
    );

    expect(lockTimeoutTable($blocked))->toBe('classroom_enrollments')
        ->and(fn () => $submit->handle($this->participant, $this->assignment))->toThrow(AuthorizationException::class)
        ->and(AssignmentSubmission::query()->sole()->submitted_at)->toBeNull();
});

test('a submission holding the enrollment makes the removal wait; the submission is kept', function (): void {
    learnDeployment($this->project, DeploymentStatus::Succeeded, 2);
    $remove = app(RemoveClassroomParticipantAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => app(SubmitAssignmentAction::class)->handle($this->participant, $this->assignment),
        fn () => $remove->handle($this->teacher, $this->classroom, $this->enrollment),
    );

    expect(lockTimeoutTable($blocked))->toBe('classroom_enrollments');

    $remove->handle($this->teacher, $this->classroom, $this->enrollment);

    expect($this->enrollment->refresh()->status)->toBe(ClassroomEnrollmentStatus::Removed)
        ->and(AssignmentSubmission::query()->sole()->submitted_at)->not->toBeNull();
});

test('a move takes no class lock, so it never holds a seat FOR UPDATE while waiting for the class', function (): void {
    // Adding staff holds the class and then takes FOR KEY SHARE on every seat;
    // a move that held the seat and then waited for the class would deadlock
    // with it (design section 20, review of #238 item 9).
    whileTransactionRunsWithoutBlocking(
        fn () => Classroom::query()->whereKey($this->classroom->id)->lockForUpdate()->firstOrFail(),
        fn () => app(MoveProjectToWorkspaceAction::class)->handle($this->participant, $this->project),
    );

    expect($this->project->refresh()->workspace_id)->toBe($this->personal->id);
});

test('a move holding the project makes a link to an assignment wait, which then refuses the project that left the seat', function (): void {
    $second = learnAssignment($this->teacher, $this->classroom, ['title' => 'Dua']);
    $link = app(LinkAssignmentProjectAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => app(MoveProjectToWorkspaceAction::class)->handle($this->participant, $this->project),
        fn () => $link->handle($this->participant, $second, $this->project->id),
    );

    expect(lockTimeoutTable($blocked))->toBe('projects')
        ->and(fn () => $link->handle($this->participant, $second, $this->project->id))->toThrow(AssignmentProjectInvalidException::class)
        ->and(AssignmentSubmission::query()->where('assignment_id', $second->id)->exists())->toBeFalse();
});

test('adding staff while a removed seat is being deleted waits for it, then skips the seat instead of failing', function (): void {
    app(RemoveClassroomParticipantAction::class)->handle($this->teacher, $this->classroom, $this->enrollment);
    $mentor = User::factory()->create();
    addWorkspaceMember($this->host, $mentor, WorkspaceRole::Viewer);
    $add = app(AddClassroomStaffAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => app(ClassSeatEraser::class)->erase($this->enrollment->refresh(), ClassSeatEraser::REASON_PARTICIPANT_REMOVED),
        fn () => $add->handle($this->teacher, $this->classroom, $mentor->id, ClassroomStaffRole::Mentor),
    );

    expect(lockTimeoutTable($blocked))->toBe('workspaces');

    $add->handle($this->teacher, $this->classroom, $mentor->id, ClassroomStaffRole::Mentor);

    expect(Workspace::query()->whereKey($this->seat->id)->exists())->toBeFalse()
        ->and(ClassroomStaff::query()->where('user_id', $mentor->id)->exists())->toBeTrue();
});

test('a project moved while the sweep erases its seat is not deleted', function (): void {
    app(RemoveClassroomParticipantAction::class)->handle($this->teacher, $this->classroom, $this->enrollment);
    $stale = Project::query()->findOrFail($this->project->id);
    $delete = app(DeleteProjectAction::class);

    // The move holds the seat and the project; the erase's delete waits on
    // the project row, then finds it moved and leaves it.
    $blocked = whileTransactionHoldsLocks(
        fn () => app(MoveProjectToWorkspaceAction::class)->handle($this->participant, $this->project),
        fn () => $delete->handle($stale, null, expectedWorkspaceId: $this->seat->id),
    );

    expect(lockTimeoutTable($blocked))->toBe('projects')
        ->and($delete->handle($stale, null, expectedWorkspaceId: $this->seat->id))->toBeFalse()
        ->and(Project::query()->findOrFail($this->project->id)->workspace_id)->toBe($this->personal->id);
});

test('the end-of-class migration refuses to roll back while a class has ended, and rolls back and forward without', function (): void {
    $path = 'database/migrations/2026_12_01_000002_add_classroom_lifecycle.php';
    app(EndClassroomAction::class)->handle($this->teacher, $this->classroom);

    expect(fn () => $this->artisan('migrate:rollback', ['--path' => $path]))->toThrow(RuntimeException::class, '1 archived or purged class(es)');
    expect(Schema::hasColumn('classrooms', 'archived_at'))->toBeTrue();

    $this->classroom->refresh()->update(['status' => ClassroomStatus::Active]);
    $this->artisan('migrate:rollback', ['--path' => $path])->assertSuccessful();

    expect(Schema::hasColumn('classrooms', 'archived_at'))->toBeFalse()
        ->and(Schema::hasColumn('classroom_enrollments', 'removed_at'))->toBeFalse()
        ->and(Schema::hasColumn('assignment_submissions', 'project_moved_at'))->toBeFalse();

    $this->artisan('migrate')->assertSuccessful();

    expect(Schema::hasColumn('classrooms', 'purged_at'))->toBeTrue();
});
