<?php

declare(strict_types=1);

use App\Actions\Bucket\CreateBucketAction;
use App\Actions\Classroom\RemoveClassroomParticipantAction;
use App\Actions\Classroom\UpdateClassroomAction;
use App\Actions\Database\CreateDatabaseAction;
use App\Actions\Project\DeleteProjectAction;
use App\Actions\Project\MoveProjectToWorkspaceAction;
use App\Actions\Valkey\CreateValkeyAction;
use App\Data\Bucket\CreateBucketData;
use App\Data\Classroom\ClassroomSettingsData;
use App\Data\Database\CreateDatabaseData;
use App\Data\Valkey\CreateValkeyData;
use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\ClassroomNotice;
use App\Enums\ClassroomStatus;
use App\Enums\DatabaseStatus;
use App\Enums\ValkeyMode;
use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Exceptions\Classroom\ClassroomParticipantRemovedException;
use App\Exceptions\Classroom\ClassroomPurgeStartedException;
use App\Models\ClassroomEnrollment;
use App\Models\DatabaseAttachment;
use App\Models\ManagedDatabase;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\Classroom\ClassroomLifecycleNotification;
use App\Services\Learn\ClassSeatEraser;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

// Regressions from the independent review of PR #238 (ADR-026, slice A5).
// The first two are the reviewer's repros, kept as they were written and
// now expecting the correct behaviour.

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.learn.enabled' => true]);
    Queue::fake();
    Notification::fake();
    Http::fake();

    $this->teacher = User::factory()->create();
    $this->host = learnHost($this->teacher);
    $this->endsAt = CarbonImmutable::parse('2027-01-31 10:00:00', 'UTC');
    $this->travelTo($this->endsAt->subDays(60));
    $this->classroom = learnClassroom($this->teacher, $this->host, ['ends_at' => $this->endsAt]);
    $this->token = learnJoinToken($this->teacher, $this->classroom);
});

// A participant's move commits between the sweep reading the seat's projects
// and DeleteProjectAction locking one of them: the moment is the first
// project.deleting event of the erase.
test('regression: a project moved to personal while its removed seat is erased stays, with its database', function (): void {
    $participant = User::factory()->create();
    $seat = learnJoin($participant, $this->token);
    $personal = Workspace::query()->where('personal_user_id', $participant->id)->sole();
    $a = learnRunningProject($seat, $participant);
    $b = learnRunningProject($seat, $participant);
    $database = ManagedDatabase::factory()->inWorkspace($seat)->onNode(databaseNode())->create(['status' => DatabaseStatus::Ready]);
    DatabaseAttachment::query()->create(['database_id' => $database->id, 'project_id' => $b->id]);
    $enrollment = ClassroomEnrollment::query()->where('user_id', $participant->id)->sole();

    app(RemoveClassroomParticipantAction::class)->handle($this->teacher, $this->classroom, $enrollment);
    $this->travelTo(now()->addDays(15));

    $moved = null;
    Project::deleting(function (Project $deleting) use (&$moved, $participant, $a, $b): void {
        if ($moved !== null) {
            return;
        }
        $other = $deleting->id === $a->id ? $b : $a;
        $moved = app(MoveProjectToWorkspaceAction::class)->handle($participant, $other->fresh());
    });

    learnSweep();

    expect($moved)->not->toBeNull();
    $after = Project::withTrashed()->find($moved->id);

    expect($after->workspace_id)->toBe($personal->id)
        ->and($after->trashed())->toBeFalse()
        ->and(Workspace::query()->whereKey($seat->id)->exists())->toBeFalse();

    if ($moved->id === $b->id) {
        expect($database->refresh()->workspace_id)->toBe($personal->id)
            ->and($database->status)->toBe(DatabaseStatus::Ready);
    }
});

// The purge reads the class once, then erases every seat without the class
// lock; a teacher extending the class in between is now refused.
test('regression: a class cannot be reopened once its purge has started, so it never runs without its seats', function (): void {
    $first = User::factory()->create();
    $second = User::factory()->create();
    $seatOne = learnJoin($first, $this->token);
    $seatTwo = learnJoin($second, $this->token);
    learnRunningProject($seatOne, $first);
    learnRunningProject($seatTwo, $second);

    $this->travelTo($this->endsAt->addMinute());
    learnSweep();
    $this->travelTo($this->classroom->refresh()->purge_at->addMinute());

    $refused = null;
    Project::deleting(function () use (&$refused): void {
        if ($refused !== null) {
            return;
        }

        try {
            app(UpdateClassroomAction::class)->handle(
                $this->teacher,
                $this->classroom->fresh(),
                new ClassroomSettingsData(endsAt: CarbonImmutable::now()->addDays(30)),
            );
            $refused = false;
        } catch (ClassroomPurgeStartedException) {
            $refused = true;
        }
    });

    learnSweep();

    expect($refused)->toBeTrue()
        ->and($this->classroom->refresh()->status)->toBe(ClassroomStatus::Purged)
        ->and(Workspace::query()->whereKey([$seatOne->id, $seatTwo->id])->count())->toBe(0);
});

test('past purge_at the dates of the class are final over HTTP too, while its name still changes', function (): void {
    $this->travelTo($this->endsAt->addMinute());
    learnSweep();
    config(['sakala.learn.purge_paused' => true]);
    $this->travelTo($this->classroom->refresh()->purge_at->addMinute());
    learnSweep();

    foreach ([['ends_at' => now()->addDays(10)->toAtomString()], ['archive_days' => 90]] as $body) {
        $this->actingAs($this->teacher, 'web')->patchJson("/api/v1/app/classrooms/{$this->classroom->id}", $body)
            ->assertConflict()
            ->assertJsonPath('code', 'CLASSROOM_PURGE_STARTED');
    }

    $this->actingAs($this->teacher, 'web')->patchJson("/api/v1/app/classrooms/{$this->classroom->id}", ['name' => 'Arsip A'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Arsip A');
});

test('DeleteProjectAction leaves a project that is no longer in the expected workspace', function (): void {
    $participant = User::factory()->create();
    $seat = learnJoin($participant, $this->token);
    $project = learnRunningProject($seat, $participant);
    $stale = Project::query()->findOrFail($project->id);
    app(MoveProjectToWorkspaceAction::class)->handle($participant, $project);

    expect(app(DeleteProjectAction::class)->handle($stale, null, expectedWorkspaceId: $seat->id))->toBeFalse()
        ->and(Project::query()->whereKey($project->id)->exists())->toBeTrue();
});

test('a closed seat creates no database, bucket, or Valkey store', function (): void {
    $participant = User::factory()->create();
    $seat = learnJoin($participant, $this->token);
    $enrollment = ClassroomEnrollment::query()->where('user_id', $participant->id)->sole();

    app(RemoveClassroomParticipantAction::class)->handle($this->teacher, $this->classroom, $enrollment);

    expect(fn () => app(CreateDatabaseAction::class)->handle($participant, $seat, new CreateDatabaseData(name: 'db', region: null)))->toThrow(ClassroomParticipantRemovedException::class)
        ->and(fn () => app(CreateBucketAction::class)->handle($participant, $seat, new CreateBucketData(name: 'b', region: null)))->toThrow(ClassroomParticipantRemovedException::class)
        ->and(fn () => app(CreateValkeyAction::class)->handle($participant, $seat, new CreateValkeyData(name: 'v', mode: ValkeyMode::cases()[0], maxmemoryMb: 32, region: null, project: null)))->toThrow(ClassroomParticipantRemovedException::class);

    $other = User::factory()->create();
    $otherSeat = learnJoin($other, $this->token);
    $this->travelTo($this->endsAt->addMinute());

    expect(fn () => app(CreateDatabaseAction::class)->handle($other, $otherSeat, new CreateDatabaseData(name: 'db', region: null)))->toThrow(ClassroomArchivedException::class);
});

test('erasing never touches a workspace that is not a class seat', function (): void {
    $participant = User::factory()->create();
    learnJoin($participant, $this->token);
    $enrollment = ClassroomEnrollment::query()->where('user_id', $participant->id)->sole();
    $team = teamWorkspace($participant);
    $teamProject = Project::factory()->inWorkspace($team, $participant)->create();

    // A corrupted row pointing at a team.
    ClassroomEnrollment::query()->whereKey($enrollment->id)->update(['seat_workspace_id' => $team->id]);

    app(ClassSeatEraser::class)->erase($enrollment->refresh(), ClassSeatEraser::REASON_PARTICIPANT_REMOVED);

    expect(Workspace::query()->whereKey($team->id)->exists())->toBeTrue()
        ->and(Project::query()->whereKey($teamProject->id)->exists())->toBeTrue();
});

test('moving ends_at inside the reminder window reminds participants of the new date once', function (): void {
    $participant = User::factory()->create();
    learnJoin($participant, $this->token);

    $this->travelTo($this->endsAt->subDays(6));
    learnSweep();
    $newEnd = $this->endsAt->subDays(2);
    $this->actingAs($this->teacher, 'web')->patchJson("/api/v1/app/classrooms/{$this->classroom->id}", ['ends_at' => $newEnd->toAtomString()])->assertOk();
    learnSweep();
    learnSweep();

    $reminders = Notification::sent($participant, ClassroomLifecycleNotification::class, fn (ClassroomLifecycleNotification $sent): bool => $sent->notice === ClassroomNotice::EndingSoon);
    expect($reminders)->toHaveCount(2)
        ->and($reminders->last()->endsAt?->toAtomString())->toBe($newEnd->toAtomString());
});

test('a removed participant cannot come back through the class link, only through a new invitation', function (): void {
    $participant = User::factory()->create(['email' => 'andi@example.test']);
    $this->actingAs($participant, 'web')->postJson("/api/v1/app/classroom-invites/{$this->token}/accept")->assertCreated();
    $enrollment = ClassroomEnrollment::query()->where('user_id', $participant->id)->sole();
    app(RemoveClassroomParticipantAction::class)->handle($this->teacher, $this->classroom, $enrollment);

    $this->actingAs($participant, 'web')->postJson("/api/v1/app/classroom-invites/{$this->token}/accept")
        ->assertConflict()
        ->assertJsonPath('code', 'CLASSROOM_PARTICIPANT_REMOVED')
        ->assertJsonPath('message', ClassroomParticipantRemovedException::MESSAGE_JOIN);

    // Still refused once the removed seat is deleted: the row keeps the account link until the purge.
    $this->travelTo(now()->addDays(15));
    learnSweep();
    expect($enrollment->refresh()->seat_workspace_id)->toBeNull()
        ->and($enrollment->user_id)->toBe($participant->id);
    $freshToken = learnJoinToken($this->teacher, $this->classroom);
    $this->actingAs($participant, 'web')->postJson("/api/v1/app/classroom-invites/{$freshToken}/accept")
        ->assertConflict()
        ->assertJsonPath('code', 'CLASSROOM_PARTICIPANT_REMOVED');

    // A new invitation from the teacher lets them back in.
    $tokens = learnInvite($this->teacher, $this->classroom, "nama,email\nAndi,andi@example.test\n");
    $this->actingAs($participant, 'web')->postJson("/api/v1/app/classroom-invites/{$tokens['andi@example.test']}/accept")->assertCreated();

    expect(ClassroomEnrollment::query()->where('user_id', $participant->id)->where('status', ClassroomEnrollmentStatus::Active)->exists())->toBeTrue();
});

test('the CSV invitation a removed participant once accepted cannot be used again', function (): void {
    $participant = User::factory()->create(['email' => 'budi@example.test']);
    $tokens = learnInvite($this->teacher, $this->classroom, "nama,email\nBudi,budi@example.test\n");
    $this->actingAs($participant, 'web')->postJson("/api/v1/app/classroom-invites/{$tokens['budi@example.test']}/accept")->assertCreated();
    $enrollment = ClassroomEnrollment::query()->where('user_id', $participant->id)->sole();
    app(RemoveClassroomParticipantAction::class)->handle($this->teacher, $this->classroom, $enrollment);

    $this->actingAs($participant, 'web')->postJson("/api/v1/app/classroom-invites/{$tokens['budi@example.test']}/accept")
        ->assertNotFound()
        ->assertJsonPath('code', 'CLASSROOM_INVITE_INVALID');
});

test('SAKALA_CLASSROOM_PURGE_PAUSED stops every deletion and warns, while reminders and the archive go on', function (): void {
    config(['sakala.learn.purge_paused' => true]);
    Log::spy();
    $participant = User::factory()->create();
    $seat = learnJoin($participant, $this->token);
    $removed = User::factory()->create();
    $removedSeat = learnJoin($removed, $this->token);
    app(RemoveClassroomParticipantAction::class)->handle($this->teacher, $this->classroom, ClassroomEnrollment::query()->where('user_id', $removed->id)->sole());

    $this->travelTo($this->endsAt->addMinute());
    expect(learnSweep()->archived)->toBe(1);

    $this->travelTo($this->endsAt->addDays(30)->addMinute());
    $sweep = learnSweep();

    expect($sweep->purgePaused)->toBeTrue()
        ->and($sweep->purged)->toBe(0)
        ->and($sweep->seatsDeleted)->toBe(0)
        ->and($this->classroom->refresh()->status)->toBe(ClassroomStatus::Archived)
        ->and(Workspace::query()->whereKey([$seat->id, $removedSeat->id])->count())->toBe(2);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'SAKALA_CLASSROOM_PURGE_PAUSED'));

    // Off again: the next run purges.
    config(['sakala.learn.purge_paused' => false]);
    expect(learnSweep()->purged)->toBe(1);
});
