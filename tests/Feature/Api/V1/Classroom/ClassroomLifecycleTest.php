<?php

declare(strict_types=1);

use App\Actions\Assignment\LinkAssignmentProjectAction;
use App\Actions\Assignment\SubmitAssignmentAction;
use App\Actions\Deployment\CreateDeploymentAction;
use App\Data\Deployment\CreateDeploymentData;
use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\AssignmentCheckResult;
use App\Enums\AssignmentCheckTrigger;
use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\ClassroomNotice;
use App\Enums\ClassroomStaffRole;
use App\Enums\ClassroomStatus;
use App\Enums\DatabaseStatus;
use App\Enums\DeploymentStatus;
use App\Enums\RuntimeStatus;
use App\Enums\WorkspaceRole;
use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Models\AgentCommand;
use App\Models\Assignment;
use App\Models\AssignmentCheck;
use App\Models\AssignmentSnapshot;
use App\Models\AssignmentSubmission;
use App\Models\AuditEvent;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\DatabaseAttachment;
use App\Models\ManagedDatabase;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\Classroom\ClassroomLifecycleNotification;
use App\Notifications\UserAlertNotification;
use App\Services\Learn\ClassSeatSleeper;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

// The end of a class (ADR-026, slice A5): classrooms:sweep along the whole
// timeline with the clock frozen at each step, a teacher ending a class early
// or bringing it back, and what the purge keeps.

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.learn.enabled' => true]);
    Queue::fake();
    Notification::fake();
    Http::fake();

    $this->teacher = User::factory()->create();
    $this->mentor = User::factory()->create();
    $this->host = learnHost($this->teacher);
    $this->endsAt = CarbonImmutable::parse('2027-01-31 10:00:00', 'UTC');
    $this->travelTo($this->endsAt->subDays(60));
    $this->classroom = learnClassroom($this->teacher, $this->host, ['ends_at' => $this->endsAt, 'asks_student_number' => true]);
    addWorkspaceMember($this->host, $this->mentor, WorkspaceRole::Viewer);
    addClassroomStaff($this->classroom, $this->mentor, ClassroomStaffRole::Mentor);

    $this->participant = User::factory()->create(['name' => 'Andi Peserta']);
    $this->token = learnJoinToken($this->teacher, $this->classroom);
    $this->seat = learnJoin($this->participant, $this->token, '2311102');
    $this->enrollment = ClassroomEnrollment::query()->where('user_id', $this->participant->id)->sole();
    $this->project = learnRunningProject($this->seat, $this->participant);

    $this->assignment = learnAssignment($this->teacher, $this->classroom);
    app(LinkAssignmentProjectAction::class)->handle($this->participant, $this->assignment, $this->project->id);
    $this->submission = app(SubmitAssignmentAction::class)->handle($this->participant, $this->assignment);
    AssignmentCheck::query()->create([
        'submission_id' => $this->submission->id,
        'deployment_id' => $this->project->active_deployment_id,
        'trigger' => AssignmentCheckTrigger::Deploy,
        'result' => AssignmentCheckResult::Passed,
        'http_status' => 200,
        'duration_ms' => 40,
        'checked_at' => now(),
    ]);
});

/** Lifecycle notices $user got, of one kind. */
function lifecycleNotices(User $user, ClassroomNotice $notice): int
{
    return Notification::sent($user, ClassroomLifecycleNotification::class, fn (ClassroomLifecycleNotification $sent): bool => $sent->notice === $notice)->count();
}

function classroomSleepCommands(Project $project): int
{
    return AgentCommand::query()
        ->where('project_id', $project->id)
        ->where('type', AgentCommandType::SleepProject)
        ->where('request_context->actor_id', ClassSeatSleeper::SLEEP_ACTOR_ID)
        ->count();
}

test('the whole timeline, each step once however often the sweep runs', function (): void {
    // Eight days before the end: nothing yet.
    $this->travelTo($this->endsAt->subDays(8));
    expect(learnSweep()->endReminded)->toBe(0)
        ->and(lifecycleNotices($this->participant, ClassroomNotice::EndingSoon))->toBe(0);

    // Seven days before: one reminder, with the dates, also in the bell.
    $this->travelTo($this->endsAt->subDays(7)->addMinute());
    expect(learnSweep()->endReminded)->toBe(1)
        ->and(learnSweep()->endReminded)->toBe(0)
        ->and(lifecycleNotices($this->participant, ClassroomNotice::EndingSoon))->toBe(1)
        ->and(lifecycleNotices($this->teacher, ClassroomNotice::EndingSoon))->toBe(0);
    Notification::assertSentTo($this->participant, ClassroomLifecycleNotification::class, fn (ClassroomLifecycleNotification $sent): bool => $sent->notice === ClassroomNotice::EndingSoon
        && $sent->endsAt?->equalTo($this->endsAt) === true
        && $sent->deletesAt->equalTo($this->endsAt->addDays(30)));
    Notification::assertSentTo($this->participant, UserAlertNotification::class);
    expect($this->classroom->refresh()->end_reminded_at)->not->toBeNull();
    $freshToken = learnJoinToken($this->teacher, $this->classroom);

    // At the end: archived, the running project asleep, deploys refused.
    $this->travelTo($this->endsAt->addMinute());
    $sweep = learnSweep();
    $this->classroom->refresh();

    expect($sweep->archived)->toBe(1)
        ->and($this->classroom->status)->toBe(ClassroomStatus::Archived)
        ->and($this->classroom->archived_at?->equalTo(now()))->toBeTrue()
        ->and($this->classroom->purge_at?->equalTo($this->endsAt->addDays(30)))->toBeTrue()
        ->and(classroomSleepCommands($this->project))->toBe(1)
        ->and(lifecycleNotices($this->participant, ClassroomNotice::Ended))->toBe(1);

    $sleep = AgentCommand::query()->where('project_id', $this->project->id)->where('type', AgentCommandType::SleepProject)->sole();
    expect($sleep->isIdleSleep())->toBeTrue('a class sleep keeps the project wakeable, like an idle sleep');

    expect(learnSweep()->archived)->toBe(0)
        ->and(classroomSleepCommands($this->project))->toBe(1)
        ->and(lifecycleNotices($this->participant, ClassroomNotice::Ended))->toBe(1);

    // The class link answers that the class ended; staff see no live link.
    $this->actingAs(User::factory()->create(), 'web')->postJson("/api/v1/app/classroom-invites/{$freshToken}/accept")
        ->assertStatus(409)->assertJsonPath('code', 'CLASSROOM_ARCHIVED');
    $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/classrooms/{$this->classroom->id}")
        ->assertJsonPath('data.join_link_expires_at', null);

    expect(fn () => app(CreateDeploymentAction::class)->handle($this->project, $this->participant, new CreateDeploymentData(branch: 'main', commit_sha: str_repeat('a', 40))))
        ->toThrow(ClassroomArchivedException::class);
    $this->actingAs($this->participant, 'web')
        ->postJson('/api/v1/app/projects', ['name' => 'Baru', 'repository_url' => 'https://github.com/gmedia/baru', 'branch' => 'main', 'workspace_id' => $this->seat->id])
        ->assertStatus(409)
        ->assertJsonPath('code', 'CLASSROOM_ARCHIVED');

    // Staff still read the seat; the participant still sees the class and when the seat goes.
    $this->actingAs($this->mentor, 'web')->getJson("/api/v1/app/projects/{$this->project->id}")->assertOk();
    $this->actingAs($this->participant, 'web')->getJson("/api/v1/app/workspaces/{$this->seat->id}")
        ->assertOk()
        ->assertJsonPath('data.classroom.status', 'archived')
        ->assertJsonPath('data.classroom.seat_deletes_at', $this->endsAt->addDays(30)->toAtomString());

    // Fifteen days before the purge: nothing; fourteen: the first purge reminder.
    $purgeAt = $this->endsAt->addDays(30);
    $this->travelTo($purgeAt->subDays(15));
    expect(learnSweep()->purgeReminded)->toBe(0);

    $this->travelTo($purgeAt->subDays(14)->addMinute());
    expect(learnSweep()->purgeReminded)->toBe(1)
        ->and(learnSweep()->purgeReminded)->toBe(0)
        ->and(lifecycleNotices($this->participant, ClassroomNotice::PurgeSoon))->toBe(1);

    // Three days before: the last one.
    $this->travelTo($purgeAt->subDays(3)->addMinute());
    expect(learnSweep()->purgeReminded)->toBe(1)
        ->and(learnSweep()->purgeReminded)->toBe(0)
        ->and(lifecycleNotices($this->participant, ClassroomNotice::PurgeSoon))->toBe(2);

    // At purge_at: the seat and the participant data go, the class and its numbers stay.
    $this->travelTo($purgeAt->addMinute());
    $sweep = learnSweep();
    $this->classroom->refresh();
    $this->enrollment->refresh();
    $project = Project::withTrashed()->findOrFail($this->project->id);

    expect($sweep->purged)->toBe(1)
        ->and($sweep->seatsDeleted)->toBe(1)
        ->and($this->classroom->status)->toBe(ClassroomStatus::Purged)
        ->and($this->classroom->purged_at?->equalTo(now()))->toBeTrue()
        ->and($this->classroom->join_token_hash)->toBeNull()
        ->and(Workspace::query()->whereKey($this->seat->id)->exists())->toBeFalse()
        ->and($project->trashed())->toBeTrue()
        ->and($project->workspace_id)->toBeNull()
        ->and(AgentCommand::query()->where('project_id', $project->id)->where('type', AgentCommandType::StopProject)->exists())->toBeTrue()
        ->and($this->enrollment->status)->toBe(ClassroomEnrollmentStatus::Ended)
        ->and($this->enrollment->student_number)->toBeNull()
        ->and($this->enrollment->user_id)->toBeNull()
        ->and($this->enrollment->seat_workspace_id)->toBeNull()
        ->and(AssignmentSubmission::query()->count())->toBe(0)
        ->and(AssignmentCheck::query()->count())->toBe(0)
        // What stays: the class row, its assignments, and the enrollment row for counts.
        ->and(Classroom::query()->whereKey($this->classroom->id)->exists())->toBeTrue()
        ->and(Assignment::query()->whereKey($this->assignment->id)->exists())->toBeTrue()
        ->and(ClassroomEnrollment::query()->where('classroom_id', $this->classroom->id)->count())->toBe(1);

    // Nothing personal in the audit trail of the whole timeline.
    $audit = AuditEvent::query()->get()->toJson();
    expect($audit)->not->toContain('2311102')
        ->and($audit)->not->toContain('Andi Peserta')
        ->and($audit)->not->toContain($this->participant->email);

    // Again: nothing more.
    $again = learnSweep();
    expect($again->purged + $again->seatsDeleted + $again->purgeReminded + $again->archived + $again->endReminded)->toBe(0);

    // A purged class is read-only, and the teacher can still delete it (and then its team).
    $this->actingAs($this->teacher, 'web')->patchJson("/api/v1/app/classrooms/{$this->classroom->id}", ['name' => 'Lain'])
        ->assertStatus(409)->assertJsonPath('code', 'CLASSROOM_PURGED');
    $this->actingAs($this->teacher, 'web')->postJson("/api/v1/app/classrooms/{$this->classroom->id}/end")
        ->assertStatus(409)->assertJsonPath('code', 'CLASSROOM_PURGED');
    $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/classrooms/{$this->classroom->id}")
        ->assertOk()->assertJsonPath('data.status', 'purged')->assertJsonPath('data.purged_at', now()->toAtomString());
    $this->actingAs($this->teacher, 'web')->deleteJson("/api/v1/app/classrooms/{$this->classroom->id}")->assertNoContent();
});

test('the purge drops the seat database, bucket, and Valkey store on their nodes and deletes pending invitations', function (): void {
    $node = databaseNode();
    $database = ManagedDatabase::factory()->inWorkspace($this->seat)->onNode($node)->create(['status' => DatabaseStatus::Ready]);
    DatabaseAttachment::query()->create(['database_id' => $database->id, 'project_id' => $this->project->id]);
    learnInvite($this->teacher, $this->classroom, "nama,email,nim\nBudi,budi@example.test,2311103\n");

    $this->travelTo($this->endsAt->addMinute());
    learnSweep();
    $this->travelTo($this->endsAt->addDays(30)->addMinute());
    learnSweep();

    $database->refresh();
    expect($database->status)->toBe(DatabaseStatus::Deleting)
        ->and($database->workspace_id)->toBeNull()
        ->and(AgentCommand::query()->where('type', AgentCommandType::DropDatabase)->where('agent_node_id', $node->id)->exists())->toBeTrue()
        ->and(ClassroomEnrollment::query()->where('status', ClassroomEnrollmentStatus::Invited)->exists())->toBeFalse()
        ->and(ClassroomEnrollment::query()->whereNotNull('invited_email')->exists())->toBeFalse()
        ->and($this->classroom->refresh()->status)->toBe(ClassroomStatus::Purged);
});

test('the purge takes the deadline snapshot the snapshot sweep missed, before the participant data goes', function (): void {
    // The assignment's deadline passed while the scheduler was not taking
    // snapshots; the snapshot sweep skips a purged class, so only the purge
    // can still count it.
    $this->travelTo($this->endsAt->addMinute());
    learnSweep();
    expect(AssignmentSnapshot::query()->count())->toBe(0);

    $this->travelTo($this->endsAt->addDays(30)->addMinute());
    learnSweep();

    $snapshot = AssignmentSnapshot::query()->sole();

    expect($this->classroom->refresh()->status)->toBe(ClassroomStatus::Purged)
        ->and($snapshot->assignment_id)->toBe($this->assignment->id)
        ->and($snapshot->classroom_id)->toBe($this->classroom->id)
        ->and($snapshot->participants_count)->toBe(1)
        ->and($snapshot->suppressed)->toBeTrue()
        ->and($snapshot->taken_at->lessThanOrEqualTo(now()))->toBeTrue()
        ->and(AssignmentSubmission::query()->exists())->toBeFalse();

    // Later runs of either sweep add nothing.
    learnSweep();
    $this->artisan('assignments:snapshot')->assertSuccessful();

    expect(AssignmentSnapshot::query()->count())->toBe(1);
});

test('a class created less than 7 days before its end is reminded at once, only once', function (): void {
    $this->travelTo($this->endsAt->subDays(3));
    $short = learnClassroom($this->teacher, $this->host, ['ends_at' => CarbonImmutable::now()->addDays(3)]);
    $other = User::factory()->create();
    learnJoin($other, learnJoinToken($this->teacher, $short));

    learnSweep();
    learnSweep();

    expect(lifecycleNotices($other, ClassroomNotice::EndingSoon))->toBe(1);
});

test('a teacher ends the class early: archived now, purge counted from now, participants told', function (): void {
    $this->travelTo($this->endsAt->subDays(20));

    $this->actingAs($this->teacher, 'web')->postJson("/api/v1/app/classrooms/{$this->classroom->id}/end")
        ->assertOk()
        ->assertJsonPath('data.status', 'archived')
        ->assertJsonPath('data.ends_at', now()->toAtomString())
        ->assertJsonPath('data.archived_at', now()->toAtomString())
        ->assertJsonPath('data.purge_at', now()->addDays(30)->toAtomString());

    expect(classroomSleepCommands($this->project))->toBe(1)
        ->and(lifecycleNotices($this->participant, ClassroomNotice::Ended))->toBe(1)
        ->and(AuditEvent::query()->where('action', 'classroom.archived')->sole()->metadata)->toMatchArray(['early' => true, 'sleep_commands' => 1]);

    // Again: already ended. The sweep at the old date changes nothing.
    $this->actingAs($this->teacher, 'web')->postJson("/api/v1/app/classrooms/{$this->classroom->id}/end")
        ->assertStatus(409)->assertJsonPath('code', 'CLASSROOM_ARCHIVED');
    $this->travelTo($this->endsAt->addMinute());
    expect(learnSweep()->archived)->toBe(0)->and(classroomSleepCommands($this->project))->toBe(1);
});

test('an admin ending a class takes the teacher\'s path: archived, projects asleep, participants told, and marked', function (): void {
    $admin = adminApiAdmin();
    $this->travelTo($this->endsAt->subDays(20));

    $this->actingAs($admin, 'web')
        ->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/end", ['reason' => 'Pengajar tidak bisa dihubungi'])
        ->assertOk()
        ->assertJsonPath('data.status', 'archived')
        ->assertJsonPath('data.ends_at', now()->toAtomString())
        ->assertJsonPath('data.ended_by_admin_at', now()->toAtomString());

    $this->classroom->refresh();

    expect($this->classroom->archived_at?->toAtomString())->toBe(now()->toAtomString())
        ->and($this->classroom->purge_at?->toAtomString())->toBe(now()->addDays(30)->toAtomString())
        ->and(classroomSleepCommands($this->project))->toBe(1)
        ->and(lifecycleNotices($this->participant, ClassroomNotice::Ended))->toBe(1)
        ->and(AuditEvent::query()->where('action', 'classroom.archived')->sole()->actor_id)->toBe((string) $admin->id)
        ->and(AuditEvent::query()->where('action', 'classroom.admin_ended')->sole()->metadata)->toMatchArray(['already_ended' => false]);

    // A deploy from the seat is refused like after any end.
    expect(fn () => app(CreateDeploymentAction::class)->handle($this->project, $this->participant, new CreateDeploymentData(branch: 'main', commit_sha: str_repeat('e', 40))))
        ->toThrow(ClassroomArchivedException::class);

    // The sweep at the old date has nothing left to do; a retried request changes nothing.
    $this->actingAs($admin, 'web')->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/end", ['reason' => 'Lagi'])->assertOk();
    $this->travelTo($this->endsAt->addMinute());

    expect(learnSweep()->archived)->toBe(0)
        ->and(classroomSleepCommands($this->project))->toBe(1)
        ->and(AuditEvent::query()->where('action', 'classroom.admin_ended')->count())->toBe(1);
});

test('an admin ending a class past ends_at that the sweep has not archived yet archives it at its own end', function (): void {
    $this->travelTo($this->endsAt->addMinutes(10));

    $this->actingAs(adminApiAdmin(), 'web')
        ->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/end", ['reason' => 'Tutup'])
        ->assertOk()
        ->assertJsonPath('data.status', 'archived')
        ->assertJsonPath('data.ends_at', $this->endsAt->toAtomString());

    expect($this->classroom->refresh()->purge_at?->toAtomString())->toBe($this->endsAt->addDays(30)->toAtomString())
        ->and(AuditEvent::query()->where('action', 'classroom.archived')->sole()->metadata)->toMatchArray(['early' => false])
        ->and(AuditEvent::query()->where('action', 'classroom.admin_ended')->sole()->metadata)->toMatchArray(['already_ended' => true]);
});

test('an admin reopening a class uses the teacher\'s reopen rules: back to active, then final once the purge starts', function (): void {
    $admin = adminApiAdmin();
    $this->travelTo($this->endsAt->subDays(20));
    $this->actingAs($admin, 'web')->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/end", ['reason' => 'Tutup'])->assertOk();

    $this->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/reopen", ['ends_at' => $this->endsAt->toAtomString(), 'reason' => 'Salah kelas'])
        ->assertOk()
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.ended_by_admin_at', null)
        ->assertJsonPath('data.has_ended', false);

    $this->classroom->refresh();

    expect($this->classroom->archived_at)->toBeNull()
        ->and($this->classroom->purge_at)->toBeNull()
        ->and(AuditEvent::query()->where('action', 'classroom.admin_reopened')->sole()->metadata)->toMatchArray(['was_ended_by_admin' => true, 'was_archived' => true]);

    // The sweep ends it again at the date the admin chose.
    $this->travelTo($this->endsAt->addMinute());
    expect(learnSweep()->archived)->toBe(1);

    // Past purge_at the dates are final, for an admin too.
    $this->travelTo($this->endsAt->addDays(30)->addMinute());
    // Held at the purge (emergency switch), so the class stays archived past purge_at.
    config(['sakala.learn.purge_paused' => true]);
    learnSweep();

    $this->actingAs($admin, 'web')
        ->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/reopen", ['ends_at' => $this->endsAt->addDays(60)->toAtomString(), 'reason' => 'Terlambat'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'CLASSROOM_PURGE_STARTED');

    config(['sakala.learn.purge_paused' => false]);
    learnSweep();

    expect($this->classroom->refresh()->status)->toBe(ClassroomStatus::Purged);

    $this->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/reopen", ['ends_at' => $this->endsAt->addDays(60)->toAtomString(), 'reason' => 'Terlambat'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'CLASSROOM_PURGED');
});

test('only a teacher ends a class', function (): void {
    foreach ([$this->mentor, $this->participant, User::factory()->create()] as $user) {
        $this->actingAs($user, 'web')->postJson("/api/v1/app/classrooms/{$this->classroom->id}/end")->assertForbidden();
    }

    expect($this->classroom->refresh()->status)->toBe(ClassroomStatus::Active);
});

test('a later ends_at brings an archived class back, and the sweep ends it again at the new date', function (): void {
    $this->travelTo($this->endsAt->addMinute());
    learnSweep();
    $newEnd = CarbonImmutable::now()->addDays(20);

    $this->actingAs($this->teacher, 'web')
        ->patchJson("/api/v1/app/classrooms/{$this->classroom->id}", ['ends_at' => $newEnd->toAtomString()])
        ->assertOk()
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.archived_at', null)
        ->assertJsonPath('data.purge_at', null);

    expect(AuditEvent::query()->where('action', 'classroom.reopened')->exists())->toBeTrue()
        ->and($this->classroom->refresh()->end_reminded_at)->toBeNull();

    // Deploys work again, and the new end has its own reminder and archive.
    app(CreateDeploymentAction::class)->handle($this->project, $this->participant, new CreateDeploymentData(branch: 'main', commit_sha: str_repeat('b', 40)));

    $this->travelTo($newEnd->subDays(6));
    expect(learnSweep()->endReminded)->toBe(1);
    $this->travelTo($newEnd->addMinute());
    expect(learnSweep()->archived)->toBe(1);
});

test('new archive days on an ended class move purge_at, which must stay ahead', function (): void {
    $this->travelTo($this->endsAt->addDays(20));
    learnSweep();

    $this->actingAs($this->teacher, 'web')
        ->patchJson("/api/v1/app/classrooms/{$this->classroom->id}", ['archive_days' => 60])
        ->assertOk()
        ->assertJsonPath('data.purge_at', $this->endsAt->addDays(60)->toAtomString());

    $this->actingAs($this->teacher, 'web')
        ->patchJson("/api/v1/app/classrooms/{$this->classroom->id}", ['archive_days' => 14])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('archive_days');

    $this->actingAs($this->teacher, 'web')
        ->patchJson("/api/v1/app/classrooms/{$this->classroom->id}", ['archive_days' => 91])
        ->assertUnprocessable();

    expect($this->classroom->refresh()->purge_at?->equalTo($this->endsAt->addDays(60)))->toBeTrue();
});

test('the sweep keeps running while Learn is switched off, so retention holds', function (): void {
    config(['sakala.learn.enabled' => false]);

    $this->travelTo($this->endsAt->addMinute());
    expect(learnSweep()->archived)->toBe(1);
    $this->travelTo($this->endsAt->addDays(30)->addMinute());
    expect(learnSweep()->purged)->toBe(1);

    // The class endpoints are gone meanwhile.
    $this->actingAs($this->teacher, 'web')->postJson("/api/v1/app/classrooms/{$this->classroom->id}/end")->assertNotFound();
});

test('a seat whose database a node is still creating keeps the class archived until a later run', function (): void {
    $node = databaseNode();
    $database = ManagedDatabase::factory()->inWorkspace($this->seat)->onNode($node)->create(['status' => DatabaseStatus::Provisioning]);
    // The node claimed the CreateDatabase, so deleting answers DATABASE_BUSY.
    AgentCommand::factory()->create([
        'type' => AgentCommandType::CreateDatabase,
        'status' => AgentCommandStatus::Running,
        'agent_node_id' => $node->id,
        'database_id' => $database->id,
        'project_id' => null,
    ]);

    $this->travelTo($this->endsAt->addMinute());
    learnSweep();
    $this->travelTo($this->endsAt->addDays(30)->addMinute());
    $sweep = learnSweep();

    expect($sweep->purged)->toBe(0)
        ->and($sweep->failed)->toBeGreaterThan(0)
        ->and($this->classroom->refresh()->status)->toBe(ClassroomStatus::Archived)
        ->and(Workspace::query()->whereKey($this->seat->id)->exists())->toBeTrue();

    // The node finishes; the next run completes the purge.
    AgentCommand::query()->where('database_id', $database->id)->update(['status' => AgentCommandStatus::Succeeded]);
    $database->update(['status' => DatabaseStatus::Ready]);

    expect(learnSweep()->purged)->toBe(1);
});

test('a deployment of the seat finishing after the archive does not reopen anything', function (): void {
    learnDeployment($this->project, DeploymentStatus::Queued, 2);
    $this->travelTo($this->endsAt->addMinute());
    learnSweep();

    expect($this->classroom->refresh()->status)->toBe(ClassroomStatus::Archived);
});

test('a project put to sleep by the end of the class keeps its deployment and can still be woken for review', function (): void {
    $node = idleSleepNode();
    $project = Project::factory()->inWorkspace($this->seat, $this->participant)->create();
    learnDeployment($project, DeploymentStatus::Succeeded, 1, ['agent_node_id' => $node->id]);

    $this->travelTo($this->endsAt->addMinute());
    learnSweep();

    $sleep = AgentCommand::query()->where('project_id', $project->id)->where('type', AgentCommandType::SleepProject)->sole();
    $this->withHeaders(idleSleepHeaders($node))->postJson("/api/agent/v1/commands/{$sleep->id}/claim")->assertOk();
    $this->withHeaders(idleSleepHeaders($node))->postJson("/api/agent/v1/commands/{$sleep->id}/complete", ['result' => null])->assertNoContent();

    $project->refresh();
    expect($project->runtime_status)->toBe(RuntimeStatus::Sleeping)
        ->and($project->active_deployment_id)->not->toBeNull();

    // A visitor (or a teacher opening the URL) wakes it; the class only refuses deploys.
    $this->postJson("/api/v1/public/projects/{$project->slug}/wake")->assertStatus(202);
    expect(AgentCommand::query()->where('project_id', $project->id)->where('type', AgentCommandType::WakeProject)->exists())->toBeTrue();
});
