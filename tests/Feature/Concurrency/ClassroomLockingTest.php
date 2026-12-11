<?php

declare(strict_types=1);

use App\Actions\Auth\DeleteAccountAction;
use App\Actions\Classroom\AddClassroomStaffAction;
use App\Actions\Classroom\ChangeClassroomStaffRoleAction;
use App\Actions\Classroom\CreateClassroomAction;
use App\Actions\Classroom\CreateClassroomJoinLinkAction;
use App\Actions\Classroom\ImportClassroomRosterAction;
use App\Actions\Classroom\JoinClassroomAction;
use App\Actions\Classroom\RemoveClassroomStaffAction;
use App\Actions\Classroom\RevokeClassroomInvitationAction;
use App\Actions\Workspace\RemoveWorkspaceMemberAction;
use App\Data\Classroom\ClassroomSettingsData;
use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\ClassroomStaffRole;
use App\Enums\WorkspaceRole;
use App\Enums\WorkspaceType;
use App\Exceptions\Classroom\ClassroomAlreadyJoinedException;
use App\Exceptions\Classroom\ClassroomFullException;
use App\Exceptions\Classroom\ClassroomInviteInvalidException;
use App\Exceptions\Classroom\ClassroomLastTeacherException;
use App\Exceptions\Classroom\ClassroomLimitReachedException;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\ClassroomStaff;
use App\Models\LimitProfile;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    concurrencyRequiresPostgres();

    $this->artisan('migrate:fresh');
    config(['sakala.learn.enabled' => true]);

    $this->teacher = User::factory()->create();
    $this->host = learnHost($this->teacher, ['max_classroom_participants' => 1]);
    $this->classroom = learnClassroom($this->teacher, $this->host);
    $this->token = learnJoinToken($this->teacher, $this->classroom);
});

test('two accounts cannot both take the last place: the count runs under the class row lock', function (): void {
    $first = User::factory()->create();
    $second = User::factory()->create();
    $join = app(JoinClassroomAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => $join->handle($first, $this->token, null),
        fn () => $join->handle($second, $this->token, null),
    );

    expect(lockTimeoutTable($blocked))->toBe('classrooms')
        ->and(fn () => $join->handle($second, $this->token, null))->toThrow(ClassroomFullException::class)
        ->and(ClassroomEnrollment::query()->count())->toBe(1)
        ->and(ClassroomEnrollment::query()->sole()->user_id)->toBe($first->id)
        ->and(Workspace::query()->where('type', WorkspaceType::ClassSeat)->count())->toBe(1);
});

test('one account joining twice at once gets one seat', function (): void {
    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update(['max_classroom_participants' => 10]);
    $participant = User::factory()->create();
    $join = app(JoinClassroomAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => $join->handle($participant, $this->token, null),
        fn () => $join->handle($participant, $this->token, null),
    );

    expect(lockTimeoutTable($blocked))->toBe('classrooms')
        ->and(fn () => $join->handle($participant, $this->token, null))->toThrow(ClassroomAlreadyJoinedException::class)
        ->and(Workspace::query()->where('type', WorkspaceType::ClassSeat)->count())->toBe(1);
});

test('a join waiting on a link being replaced answers invalid instead of using the old token', function (): void {
    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update(['max_classroom_participants' => 10]);
    $participant = User::factory()->create();
    $join = app(JoinClassroomAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => app(CreateClassroomJoinLinkAction::class)->handle($this->teacher, $this->classroom),
        fn () => $join->handle($participant, $this->token, null),
    );

    expect(lockTimeoutTable($blocked))->toBe('classrooms')
        ->and(fn () => $join->handle($participant, $this->token, null))->toThrow(ClassroomInviteInvalidException::class)
        ->and(ClassroomEnrollment::query()->count())->toBe(0);
});

test('two classes cannot both take the host\'s last place: the count runs under the workspace row lock', function (): void {
    // The host allows 2 classes and holds 1.
    $create = app(CreateClassroomAction::class);
    $settings = new ClassroomSettingsData(name: 'Kelas', endsAt: CarbonImmutable::now()->addMonth());

    $blocked = whileTransactionHoldsLocks(
        fn () => $create->handle($this->teacher, $this->host, $settings),
        fn () => $create->handle($this->teacher, $this->host, $settings),
    );

    expect(lockTimeoutTable($blocked))->toBe('workspaces')
        ->and(fn () => $create->handle($this->teacher, $this->host, $settings))->toThrow(ClassroomLimitReachedException::class)
        ->and(Classroom::query()->where('host_workspace_id', $this->host->id)->count())->toBe(2);
});

test('the partial unique index refuses a second active enrollment of one account on PostgreSQL', function (): void {
    $participant = User::factory()->create();
    app(JoinClassroomAction::class)->handle($participant, $this->token, null);

    expect(fn () => ClassroomEnrollment::query()->create([
        'classroom_id' => $this->classroom->id,
        'user_id' => $participant->id,
        'status' => ClassroomEnrollmentStatus::Active,
        'source' => 'link',
    ]))->toThrow(UniqueConstraintViolationException::class, 'classroom_enrollments_active_user_unique');
});

test('regression: a join waiting on a teacher deleting the account goes through afterwards without that teacher', function (): void {
    Notification::fake();
    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update(['max_classroom_participants' => 10]);
    // The teacher is a member of a host someone else owns, so the account can go.
    $leaving = User::factory()->create();
    addWorkspaceMember($this->host, $leaving, WorkspaceRole::Member);
    addClassroomStaff($this->classroom, $leaving, ClassroomStaffRole::Teacher);
    $participant = User::factory()->create();
    $join = app(JoinClassroomAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => app(DeleteAccountAction::class)->handle($leaving),
        fn () => $join->handle($participant, $this->token, null),
    );

    // Users come first, so the join waits on the deleted row instead of
    // holding the class while the deletion reaches it (40P01 before).
    expect(lockTimeoutTable($blocked))->toBe('users');

    $enrollment = $join->handle($participant, $this->token, null);
    $seat = Workspace::query()->findOrFail($enrollment->seat_workspace_id);

    expect($seat->roleOf($this->teacher))->toBe(WorkspaceRole::Viewer)
        ->and(WorkspaceMember::query()->where('workspace_id', $seat->id)->where('user_id', $leaving->id)->exists())->toBeFalse();
});

test('regression: a join waiting on a teacher leaving the host does not make them a viewer', function (): void {
    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update(['max_classroom_participants' => 10]);
    $leaving = User::factory()->create();
    $membership = addWorkspaceMember($this->host, $leaving, WorkspaceRole::Member);
    addClassroomStaff($this->classroom, $leaving, ClassroomStaffRole::Teacher);
    $participant = User::factory()->create();
    $join = app(JoinClassroomAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => app(RemoveWorkspaceMemberAction::class)->handle($this->teacher, $this->host, $membership),
        fn () => $join->handle($participant, $this->token, null),
    );

    expect(lockTimeoutTable($blocked))->toBe('classrooms');

    $seat = Workspace::query()->findOrFail($join->handle($participant, $this->token, null)->seat_workspace_id);

    expect($seat->roleOf($leaving))->toBeNull()
        ->and($seat->roleOf($this->teacher))->toBe(WorkspaceRole::Viewer);
});

test('regression: removing a teacher waits on a join holding the class, then takes the new seat too', function (): void {
    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update(['max_classroom_participants' => 10]);
    $leaving = User::factory()->create();
    $membership = addWorkspaceMember($this->host, $leaving, WorkspaceRole::Member);
    addClassroomStaff($this->classroom, $leaving, ClassroomStaffRole::Teacher);
    $participant = User::factory()->create();
    $remove = app(RemoveWorkspaceMemberAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => app(JoinClassroomAction::class)->handle($participant, $this->token, null),
        fn () => $remove->handle($this->teacher, $this->host, $membership),
    );

    expect(lockTimeoutTable($blocked))->toBe('classrooms');

    $remove->handle($this->teacher, $this->host, $membership->fresh());
    $seat = Workspace::query()->findOrFail(ClassroomEnrollment::query()->where('user_id', $participant->id)->value('seat_workspace_id'));

    expect($seat->roleOf($leaving))->toBeNull();
});

test('regression: rolling the migration back is refused while class seats exist', function (): void {
    app(JoinClassroomAction::class)->handle(User::factory()->create(), $this->token, null);

    expect(fn () => $this->artisan('migrate:rollback', ['--path' => 'database/migrations/2026_11_30_000002_create_classrooms_tables.php']))
        ->toThrow(RuntimeException::class, 'class seat workspace');

    expect(Schema::hasTable('classrooms'))->toBeTrue();
});

test('the migration rolls back and forward cleanly', function (): void {
    // Newest first: the snapshot and survey columns (slice A6) reference
    // assignments and classrooms, the end-of-class migration (slice A5) adds
    // columns to them, and the assignment tables (slice A3) reference
    // classroom_enrollments.
    $this->artisan('migrate:rollback', ['--path' => 'database/migrations/2026_12_01_000003_create_assignment_snapshots_and_learn_survey.php'])->assertSuccessful();
    $this->artisan('migrate:rollback', ['--path' => 'database/migrations/2026_12_01_000002_add_classroom_lifecycle.php'])->assertSuccessful();
    $this->artisan('migrate:rollback', ['--path' => 'database/migrations/2026_12_01_000001_create_assignments_tables.php'])->assertSuccessful();
    $this->artisan('migrate:rollback', ['--path' => 'database/migrations/2026_11_30_000002_create_classrooms_tables.php'])->assertSuccessful();

    expect(Schema::hasTable('classrooms'))->toBeFalse()
        ->and(Schema::hasColumn('limit_profiles', 'max_classrooms'))->toBeFalse();

    $this->artisan('migrate')->assertSuccessful();

    expect(Schema::hasTable('classroom_enrollments'))->toBeTrue();
});

test('two imports of rosters at once run one after the other: the second skips what the first invited', function (): void {
    Notification::fake();
    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update(['max_classroom_participants' => 10]);
    $import = app(ImportClassroomRosterAction::class);
    $csv = "nama,email\nAni,ani@example.test\nBudi,budi@example.test\n";

    $blocked = whileTransactionHoldsLocks(
        fn () => $import->handle($this->teacher, $this->classroom, $csv),
        fn () => $import->handle($this->teacher, $this->classroom, $csv),
    );

    $second = $import->handle($this->teacher, $this->classroom, $csv);

    expect(lockTimeoutTable($blocked))->toBe('classrooms')
        ->and($second->invited)->toBe(0)
        ->and($second->skipped)->toBe(2)
        ->and(ClassroomEnrollment::query()->where('status', ClassroomEnrollmentStatus::Invited)->count())->toBe(2);
});

test('two imports cannot both take the last place', function (): void {
    Notification::fake();
    $import = app(ImportClassroomRosterAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => $import->handle($this->teacher, $this->classroom, "nama,email\nAni,ani@example.test\n"),
        fn () => $import->handle($this->teacher, $this->classroom, "nama,email\nBudi,budi@example.test\n"),
    );

    expect(lockTimeoutTable($blocked))->toBe('classrooms')
        ->and(fn () => $import->handle($this->teacher, $this->classroom, "nama,email\nBudi,budi@example.test\n"))->toThrow(ClassroomFullException::class)
        ->and(ClassroomEnrollment::query()->pluck('invited_email')->all())->toBe(['ani@example.test']);
});

test('the partial unique index keeps one invited or active row per address per class on PostgreSQL', function (): void {
    Notification::fake();
    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update(['max_classroom_participants' => 10]);
    app(ImportClassroomRosterAction::class)->handle($this->teacher, $this->classroom, "nama,email\nAni,ani@example.test\n");

    expect(fn () => ClassroomEnrollment::query()->create([
        'classroom_id' => $this->classroom->id,
        'status' => ClassroomEnrollmentStatus::Invited,
        'source' => 'csv',
        'invited_email' => 'ani@example.test',
    ]))->toThrow(UniqueConstraintViolationException::class, 'classroom_enrollments_invited_email_unique');
});

test('adding staff waits on a join holding the class, then makes them a viewer of the new seat too', function (): void {
    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update(['max_classroom_participants' => 10]);
    $mentor = User::factory()->create();
    addWorkspaceMember($this->host, $mentor, WorkspaceRole::Viewer);
    $participant = User::factory()->create();
    $add = app(AddClassroomStaffAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => app(JoinClassroomAction::class)->handle($participant, $this->token, null),
        fn () => $add->handle($this->teacher, $this->classroom, $mentor->id, ClassroomStaffRole::Mentor),
    );

    expect(lockTimeoutTable($blocked))->toBe('classrooms');

    $add->handle($this->teacher, $this->classroom, $mentor->id, ClassroomStaffRole::Mentor);
    $seat = Workspace::query()->findOrFail(ClassroomEnrollment::query()->where('user_id', $participant->id)->value('seat_workspace_id'));

    expect($seat->roleOf($mentor))->toBe(WorkspaceRole::Viewer);
});

test('a join waits on staff being added, then makes the new staff member a viewer', function (): void {
    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update(['max_classroom_participants' => 10]);
    $mentor = User::factory()->create();
    addWorkspaceMember($this->host, $mentor, WorkspaceRole::Viewer);
    $participant = User::factory()->create();
    $join = app(JoinClassroomAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => app(AddClassroomStaffAction::class)->handle($this->teacher, $this->classroom, $mentor->id, ClassroomStaffRole::Mentor),
        fn () => $join->handle($participant, $this->token, null),
    );

    expect(lockTimeoutTable($blocked))->toBe('classrooms');

    $seat = Workspace::query()->findOrFail($join->handle($participant, $this->token, null)->seat_workspace_id);

    expect($seat->roleOf($mentor))->toBe(WorkspaceRole::Viewer);
});

test('regression: staff added between the user locks and the class lock of a join start the join over, so the new seat has them', function (): void {
    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update(['max_classroom_participants' => 10]);
    $mentor = User::factory()->create();
    addWorkspaceMember($this->host, $mentor, WorkspaceRole::Viewer);
    $participant = User::factory()->create();

    $primary = DB::getDefaultConnection();
    $secondary = 'pgsql_secondary';
    config(["database.connections.{$secondary}" => config("database.connections.{$primary}")]);
    DB::purge($secondary);
    $added = false;

    // The first user lock of the join is the moment: another session adds
    // a mentor and commits before the join reaches the class row.
    DB::listen(function (QueryExecuted $query) use (&$added, $primary, $secondary, $mentor): void {
        if ($added || $query->connectionName !== $primary || ! str_contains($query->sql, 'for key share')) {
            return;
        }

        $added = true;
        DB::setDefaultConnection($secondary);

        try {
            app(AddClassroomStaffAction::class)->handle($this->teacher, $this->classroom, $mentor->id, ClassroomStaffRole::Mentor);
        } finally {
            DB::setDefaultConnection($primary);
        }
    });

    $enrollment = app(JoinClassroomAction::class)->handle($participant, $this->token, null);
    $seat = Workspace::query()->findOrFail($enrollment->seat_workspace_id);

    expect($added)->toBeTrue()
        ->and($seat->roleOf($mentor))->toBe(WorkspaceRole::Viewer)
        ->and($seat->roleOf($this->teacher))->toBe(WorkspaceRole::Viewer)
        ->and(Workspace::query()->where('type', WorkspaceType::ClassSeat)->count())->toBe(1);

    DB::purge($secondary);
});

test('removing staff waits on a join holding the class, then takes the new seat too', function (): void {
    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update(['max_classroom_participants' => 10]);
    $mentor = User::factory()->create();
    addWorkspaceMember($this->host, $mentor, WorkspaceRole::Member);
    $row = addClassroomStaff($this->classroom, $mentor, ClassroomStaffRole::Mentor);
    $participant = User::factory()->create();
    $remove = app(RemoveClassroomStaffAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => app(JoinClassroomAction::class)->handle($participant, $this->token, null),
        fn () => $remove->handle($this->teacher, $this->classroom, $row),
    );

    expect(lockTimeoutTable($blocked))->toBe('classrooms');

    $remove->handle($this->teacher, $this->classroom, $row);
    $seat = Workspace::query()->findOrFail(ClassroomEnrollment::query()->where('user_id', $participant->id)->value('seat_workspace_id'));

    expect($seat->roleOf($mentor))->toBeNull()
        ->and(ClassroomStaff::query()->whereKey($row->id)->exists())->toBeFalse();
});

test('a join waits on staff being removed, then never makes them a viewer', function (): void {
    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update(['max_classroom_participants' => 10]);
    $mentor = User::factory()->create();
    addWorkspaceMember($this->host, $mentor, WorkspaceRole::Member);
    $row = addClassroomStaff($this->classroom, $mentor, ClassroomStaffRole::Mentor);
    $participant = User::factory()->create();
    $join = app(JoinClassroomAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => app(RemoveClassroomStaffAction::class)->handle($this->teacher, $this->classroom, $row),
        fn () => $join->handle($participant, $this->token, null),
    );

    expect(lockTimeoutTable($blocked))->toBe('classrooms');

    $seat = Workspace::query()->findOrFail($join->handle($participant, $this->token, null)->seat_workspace_id);

    expect($seat->roleOf($mentor))->toBeNull()
        ->and($seat->roleOf($this->teacher))->toBe(WorkspaceRole::Viewer);
});

test('two teachers stepping down at once cannot leave the class without one', function (): void {
    $second = User::factory()->create();
    addWorkspaceMember($this->host, $second, WorkspaceRole::Member);
    $secondRow = addClassroomStaff($this->classroom, $second, ClassroomStaffRole::Teacher);
    $firstRow = ClassroomStaff::query()->where('classroom_id', $this->classroom->id)->where('user_id', $this->teacher->id)->sole();
    $change = app(ChangeClassroomStaffRoleAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => app(RemoveClassroomStaffAction::class)->handle($this->teacher, $this->classroom, $secondRow),
        fn () => $change->handle($this->teacher, $this->classroom, $firstRow, ClassroomStaffRole::Mentor),
    );

    // The host row first, as every staff path.
    expect(lockTimeoutTable($blocked))->toBe('workspaces')
        ->and(fn () => $change->handle($this->teacher, $this->classroom, $firstRow, ClassroomStaffRole::Mentor))->toThrow(ClassroomLastTeacherException::class)
        ->and($this->classroom->staffRoleOf($this->teacher))->toBe(ClassroomStaffRole::Teacher);
});

test('a teacher leaving the host while the other is removed from the class is refused once it sees the result', function (): void {
    $second = User::factory()->create();
    $membership = addWorkspaceMember($this->host, $second, WorkspaceRole::Member);
    addClassroomStaff($this->classroom, $second, ClassroomStaffRole::Teacher);
    $firstRow = ClassroomStaff::query()->where('classroom_id', $this->classroom->id)->where('user_id', $this->teacher->id)->sole();
    // The first teacher's own row goes; the second then tries to leave the team.
    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update(['max_classroom_participants' => 10]);
    $leave = app(RemoveWorkspaceMemberAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => app(RemoveClassroomStaffAction::class)->handle($this->teacher, $this->classroom, $firstRow),
        fn () => $leave->handle($second, $this->host, $membership),
    );

    expect(lockTimeoutTable($blocked))->toBe('workspaces')
        ->and(fn () => $leave->handle($second, $this->host, $membership->fresh()))->toThrow(ClassroomLastTeacherException::class)
        ->and(WorkspaceMember::query()->whereKey($membership->id)->exists())->toBeTrue();
});

test('accepting an invitation waits on its revocation, then finds the token gone', function (): void {
    Notification::fake();
    app(ImportClassroomRosterAction::class)->handle($this->teacher, $this->classroom, "nama,email\nAni,ani@example.test\n");
    $token = learnInvitationTokens()['ani@example.test'];
    $invitation = ClassroomEnrollment::query()->where('invited_email', 'ani@example.test')->sole();
    $join = app(JoinClassroomAction::class);
    $participant = User::factory()->create();

    $blocked = whileTransactionHoldsLocks(
        fn () => app(RevokeClassroomInvitationAction::class)->handle($this->teacher, $this->classroom, $invitation),
        fn () => $join->handle($participant, $token, null),
    );

    expect(lockTimeoutTable($blocked))->toBe('classrooms')
        ->and(fn () => $join->handle($participant, $token, null))->toThrow(ClassroomInviteInvalidException::class)
        ->and(ClassroomEnrollment::query()->count())->toBe(0);
});

test('regression: rolling the invitation migration back is refused while invitations exist, and works without them', function (): void {
    Notification::fake();
    $path = 'database/migrations/2026_11_30_000003_add_classroom_invitations.php';
    app(ImportClassroomRosterAction::class)->handle($this->teacher, $this->classroom, "nama,email\nAni,ani@example.test\n");

    expect(fn () => $this->artisan('migrate:rollback', ['--path' => $path]))->toThrow(RuntimeException::class, 'invited enrollment');

    ClassroomEnrollment::query()->delete();
    $this->artisan('migrate:rollback', ['--path' => $path])->assertSuccessful();

    expect(Schema::hasColumn('classroom_enrollments', 'invited_email'))->toBeFalse();

    $this->artisan('migrate')->assertSuccessful();

    expect(Schema::hasColumn('classroom_enrollments', 'invite_token_hash'))->toBeTrue();
});

test('regression: rolling the invitation migration back is refused while a participant from a CSV remains', function (): void {
    Notification::fake();
    $path = 'database/migrations/2026_11_30_000003_add_classroom_invitations.php';
    app(ImportClassroomRosterAction::class)->handle($this->teacher, $this->classroom, "nama,email\nAni,ani@example.test\n");
    app(JoinClassroomAction::class)->handle(User::factory()->create(), learnInvitationTokens()['ani@example.test'], null);

    expect(ClassroomEnrollment::query()->where('status', ClassroomEnrollmentStatus::Invited)->exists())->toBeFalse()
        ->and(fn () => $this->artisan('migrate:rollback', ['--path' => $path]))->toThrow(RuntimeException::class, '1 enrollment(s) from a CSV roster');

    expect(Schema::hasColumn('classroom_enrollments', 'invited_email'))->toBeTrue();
});
