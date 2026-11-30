<?php

declare(strict_types=1);

use App\Actions\Classroom\CreateClassroomAction;
use App\Actions\Classroom\CreateClassroomJoinLinkAction;
use App\Actions\Classroom\JoinClassroomAction;
use App\Data\Classroom\ClassroomSettingsData;
use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\WorkspaceType;
use App\Exceptions\Classroom\ClassroomAlreadyJoinedException;
use App\Exceptions\Classroom\ClassroomFullException;
use App\Exceptions\Classroom\ClassroomInviteInvalidException;
use App\Exceptions\Classroom\ClassroomLimitReachedException;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\LimitProfile;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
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

test('the migration rolls back and forward cleanly', function (): void {
    $this->artisan('migrate:rollback', ['--path' => 'database/migrations/2026_11_30_000002_create_classrooms_tables.php'])->assertSuccessful();

    expect(Schema::hasTable('classrooms'))->toBeFalse()
        ->and(Schema::hasColumn('limit_profiles', 'max_classrooms'))->toBeFalse();

    $this->artisan('migrate')->assertSuccessful();

    expect(Schema::hasTable('classroom_enrollments'))->toBeTrue();
});
