<?php

declare(strict_types=1);

use App\Actions\Assignment\LinkAssignmentProjectAction;
use App\Actions\Assignment\SubmitAssignmentAction;
use App\Actions\Auth\DeleteAccountAction;
use App\Actions\Deployment\CreateDeploymentAction;
use App\Data\Deployment\CreateDeploymentData;
use App\Enums\AgentCommandType;
use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\ClassroomNotice;
use App\Enums\ClassroomStaffRole;
use App\Enums\WorkspaceRole;
use App\Exceptions\Classroom\ClassroomParticipantRemovedException;
use App\Models\AgentCommand;
use App\Models\AssignmentSubmission;
use App\Models\AuditEvent;
use App\Models\ClassroomEnrollment;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\Classroom\ClassroomLifecycleNotification;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

// A teacher removes a participant (ADR-026, slice A5), and a participant
// deletes their account (the class seat branch of DeleteAccountAction).

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.learn.enabled' => true]);
    Queue::fake();
    Notification::fake();
    Http::fake();

    $this->teacher = User::factory()->create();
    $this->mentor = User::factory()->create();
    $this->host = learnHost($this->teacher);
    addWorkspaceMember($this->host, $this->mentor, WorkspaceRole::Viewer);
    $this->classroom = learnClassroom($this->teacher, $this->host, ['asks_student_number' => true]);
    addClassroomStaff($this->classroom, $this->mentor, ClassroomStaffRole::Mentor);
    $this->token = learnJoinToken($this->teacher, $this->classroom);

    $this->participant = User::factory()->create();
    $this->seat = learnJoin($this->participant, $this->token, '2311102');
    $this->enrollment = ClassroomEnrollment::query()->where('user_id', $this->participant->id)->sole();
    $this->project = learnRunningProject($this->seat, $this->participant);
});

function removeParticipant(object $test, User $as, string $enrollmentId): TestResponse
{
    return $test->actingAs($as, 'web')->deleteJson("/api/v1/app/classrooms/{$test->classroom->id}/participants/{$enrollmentId}");
}

test('a teacher removes a participant: seat asleep and closed to deploys, place free, participant told', function (): void {
    $removedAt = now()->toImmutable();

    removeParticipant($this, $this->teacher, $this->enrollment->id)
        ->assertOk()
        ->assertJsonPath('data.status', 'removed')
        ->assertJsonPath('data.removed_at', $removedAt->toAtomString())
        ->assertJsonPath('data.seat_deletes_at', $removedAt->addDays(14)->toAtomString())
        ->assertJsonPath('data.seat_workspace_id', $this->seat->id);

    expect(AgentCommand::query()->where('project_id', $this->project->id)->where('type', AgentCommandType::SleepProject)->count())->toBe(1)
        ->and(AuditEvent::query()->where('action', 'classroom.participant_removed')->sole()->metadata)->toMatchArray(['enrollment_id' => $this->enrollment->id, 'sleep_commands' => 1]);
    Notification::assertSentTo($this->participant, ClassroomLifecycleNotification::class, fn (ClassroomLifecycleNotification $sent): bool => $sent->notice === ClassroomNotice::Removed
        && $sent->deletesAt->toAtomString() === $removedAt->addDays(14)->toAtomString());

    // Deploys and new projects are refused; the class place is free.
    expect(fn () => app(CreateDeploymentAction::class)->handle($this->project, $this->participant, new CreateDeploymentData(branch: 'main', commit_sha: str_repeat('a', 40))))
        ->toThrow(ClassroomParticipantRemovedException::class);
    $this->actingAs($this->participant, 'web')
        ->postJson('/api/v1/app/projects', ['name' => 'Baru', 'repository_url' => 'https://github.com/gmedia/baru', 'branch' => 'main', 'workspace_id' => $this->seat->id])
        ->assertStatus(409)
        ->assertJsonPath('code', 'CLASSROOM_PARTICIPANT_REMOVED');
    $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/classrooms/{$this->classroom->id}")
        ->assertJsonPath('data.participants_count', 0);

    // The participant no longer takes part, but still owns the seat and sees when it goes.
    $this->actingAs($this->participant, 'web')->getJson("/api/v1/app/classrooms/{$this->classroom->id}/me/assignments")->assertForbidden();
    $this->actingAs($this->participant, 'web')->getJson("/api/v1/app/workspaces/{$this->seat->id}")
        ->assertOk()
        ->assertJsonPath('data.role', 'owner')
        ->assertJsonPath('data.classroom.seat_status', 'removed')
        ->assertJsonPath('data.classroom.seat_deletes_at', $removedAt->addDays(14)->toAtomString());

    // The roster filter knows the state.
    $this->actingAs($this->mentor, 'web')->getJson("/api/v1/app/classrooms/{$this->classroom->id}/participants?status=removed")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->enrollment->id);
});

test('the sweep deletes a removed seat 14 days later, not before, and clears the enrollment', function (): void {
    $removedAt = CarbonImmutable::now();
    removeParticipant($this, $this->teacher, $this->enrollment->id)->assertOk();

    $this->travelTo($removedAt->addDays(13));
    expect(learnSweep()->seatsDeleted)->toBe(0)
        ->and(Workspace::query()->whereKey($this->seat->id)->exists())->toBeTrue();

    $this->travelTo($removedAt->addDays(14)->addMinute());
    expect(learnSweep()->seatsDeleted)->toBe(1)
        ->and(learnSweep()->seatsDeleted)->toBe(0);

    $this->enrollment->refresh();
    expect(Workspace::query()->whereKey($this->seat->id)->exists())->toBeFalse()
        ->and(Project::withTrashed()->findOrFail($this->project->id)->trashed())->toBeTrue()
        ->and($this->enrollment->status)->toBe(ClassroomEnrollmentStatus::Removed)
        ->and($this->enrollment->student_number)->toBeNull()
        ->and($this->enrollment->user_id)->toBeNull()
        ->and($this->enrollment->seat_workspace_id)->toBeNull();
});

test('a removed seat goes at the class purge when that comes first', function (): void {
    $this->classroom->update(['ends_at' => now()->addDays(2), 'archive_days' => 7]);
    removeParticipant($this, $this->teacher, $this->enrollment->id)
        ->assertJsonPath('data.seat_deletes_at', now()->addDays(14)->toAtomString());

    $this->travelTo(now()->addDays(2)->addMinute());
    learnSweep();

    $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/classrooms/{$this->classroom->id}/participants")
        ->assertJsonPath('data.0.seat_deletes_at', $this->classroom->refresh()->purge_at?->toAtomString());
});

test('only a teacher removes, only an active participant of that class, and only once', function (): void {
    foreach ([$this->mentor, $this->participant] as $user) {
        removeParticipant($this, $user, $this->enrollment->id)->assertForbidden();
    }

    $other = learnClassroom($this->teacher, $this->host, ['name' => 'Kelas B']);
    $stranger = User::factory()->create();
    learnJoin($stranger, learnJoinToken($this->teacher, $other));
    $foreign = ClassroomEnrollment::query()->where('user_id', $stranger->id)->sole();
    removeParticipant($this, $this->teacher, $foreign->id)->assertNotFound()->assertJsonPath('message', 'Data tidak ditemukan.')->assertJsonMissingPath('code');

    learnInvite($this->teacher, $this->classroom, "nama,email,nim\nBudi,budi@example.test,2311103\n");
    $invited = ClassroomEnrollment::query()->where('status', ClassroomEnrollmentStatus::Invited)->sole();
    removeParticipant($this, $this->teacher, $invited->id)->assertNotFound();

    removeParticipant($this, $this->teacher, $this->enrollment->id)->assertOk();
    removeParticipant($this, $this->teacher, $this->enrollment->id)->assertNotFound();

    expect(AuditEvent::query()->where('action', 'classroom.participant_removed')->count())->toBe(1);
});

test('a removed participant may join again through the link, with a new seat', function (): void {
    removeParticipant($this, $this->teacher, $this->enrollment->id)->assertOk();

    $this->actingAs($this->participant, 'web')->postJson("/api/v1/app/classroom-invites/{$this->token}/accept", ['student_number' => '2311102'])
        ->assertCreated();

    expect(ClassroomEnrollment::query()->where('user_id', $this->participant->id)->pluck('status')->map->value->sort()->values()->all())
        ->toBe(['active', 'removed']);
});

test('removing is 404 while Learn is switched off', function (): void {
    config(['sakala.learn.enabled' => false]);

    removeParticipant($this, $this->teacher, $this->enrollment->id)->assertNotFound();
});

test('a participant deleting the account takes the seat, its submissions, and the personal data of the enrollment', function (): void {
    $assignment = learnAssignment($this->teacher, $this->classroom);
    app(LinkAssignmentProjectAction::class)->handle($this->participant, $assignment, $this->project->id);
    app(SubmitAssignmentAction::class)->handle($this->participant, $assignment);

    app(DeleteAccountAction::class)->handle($this->participant);

    $this->enrollment->refresh();
    expect(Workspace::query()->whereKey($this->seat->id)->exists())->toBeFalse()
        ->and(AssignmentSubmission::query()->count())->toBe(0)
        ->and($this->enrollment->status)->toBe(ClassroomEnrollmentStatus::Ended)
        ->and($this->enrollment->student_number)->toBeNull()
        ->and($this->enrollment->user_id)->toBeNull();
});

test('a removed participant deleting the account takes the removed seat too', function (): void {
    removeParticipant($this, $this->teacher, $this->enrollment->id)->assertOk();

    app(DeleteAccountAction::class)->handle($this->participant);

    expect(Workspace::query()->whereKey($this->seat->id)->exists())->toBeFalse()
        ->and($this->enrollment->refresh()->status)->toBe(ClassroomEnrollmentStatus::Ended)
        ->and(learnSweep()->seatsDeleted)->toBe(0);
});
