<?php

declare(strict_types=1);

use App\Actions\Auth\DeleteAccountAction;
use App\Actions\Workspace\AssignLimitProfileAction;
use App\Enums\AgentCommandType;
use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\ClassroomStaffRole;
use App\Enums\LimitProfileSource;
use App\Enums\WorkspaceRole;
use App\Models\AgentCommand;
use App\Models\AuditEvent;
use App\Models\ClassroomEnrollment;
use App\Models\ClassroomStaff;
use App\Models\EnvironmentVariable;
use App\Models\LimitProfile;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\Runtime\PilotRuntimeLimitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

// Regressions from the independent review of PR #227 (ADR-026): who of the
// staff may read class seats, the limits of a seat, and deleting a
// participant's account.

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.learn.enabled' => true]);
    Queue::fake();
    Notification::fake();
    Http::fake();

    $this->owner = User::factory()->create();
    $this->teacher = User::factory()->create();
    $this->host = learnHost($this->owner);
    addWorkspaceMember($this->host, $this->teacher, WorkspaceRole::Member);
    $this->classroom = learnClassroom($this->teacher, $this->host);
    $this->token = learnJoinToken($this->teacher, $this->classroom);
});

function seatAccessJoin(object $test, User $user): Workspace
{
    $test->actingAs($user, 'web')->postJson("/api/v1/app/classroom-invites/{$test->token}/accept")->assertCreated();

    return Workspace::query()->findOrFail(ClassroomEnrollment::query()->where('user_id', $user->id)->value('seat_workspace_id'));
}

/** A participant with a project in their seat. */
function seatWithProject(object $test): array
{
    $participant = User::factory()->create();
    $seat = seatAccessJoin($test, $participant);
    $project = Project::factory()->inWorkspace($seat, $participant)->create();

    return [$participant, $seat, $project];
}

test('regression: staff who are not in the host when someone joins do not become viewers', function (): void {
    $outsider = User::factory()->create();
    addClassroomStaff($this->classroom, $outsider, ClassroomStaffRole::Mentor);
    $viewerTeacher = User::factory()->create();
    addWorkspaceMember($this->host, $viewerTeacher, WorkspaceRole::Viewer);
    addClassroomStaff($this->classroom, $viewerTeacher, ClassroomStaffRole::Teacher);
    $viewerMentor = User::factory()->create();
    addWorkspaceMember($this->host, $viewerMentor, WorkspaceRole::Viewer);
    addClassroomStaff($this->classroom, $viewerMentor, ClassroomStaffRole::Mentor);

    $seat = seatAccessJoin($this, User::factory()->create());

    expect($seat->roleOf($this->teacher))->toBe(WorkspaceRole::Viewer)
        ->and($seat->roleOf($viewerMentor))->toBe(WorkspaceRole::Viewer)
        ->and($seat->roleOf($outsider))->toBeNull()
        ->and($seat->roleOf($viewerTeacher))->toBeNull();
});

test('regression: a teacher removed from the host loses every seat of its classes at once', function (): void {
    // A second teacher, so the class keeps one (CLASSROOM_LAST_TEACHER otherwise).
    addClassroomStaff($this->classroom, $this->owner, ClassroomStaffRole::Teacher);
    [, $seat, $project] = seatWithProject($this);
    $membership = WorkspaceMember::query()->where('workspace_id', $this->host->id)->where('user_id', $this->teacher->id)->sole();
    $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/projects/{$project->id}")->assertOk();

    $this->actingAs($this->owner, 'web')->deleteJson("/api/v1/app/workspaces/{$this->host->id}/members/{$membership->id}")->assertNoContent();

    $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/projects/{$project->id}")->assertForbidden();
    $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/workspaces/{$seat->id}")->assertForbidden();

    $audit = AuditEvent::query()->where('action', 'classroom.staff_removed')->sole();
    expect($seat->roleOf($this->teacher))->toBeNull()
        ->and(ClassroomStaff::query()->where('user_id', $this->teacher->id)->exists())->toBeFalse()
        ->and($audit->metadata)->toMatchArray(['member_user_id' => $this->teacher->id, 'role' => 'teacher', 'reason' => 'removed_from_host']);
});

test('regression: a teacher who leaves the host loses its seats', function (): void {
    // A second teacher, so the class keeps one (CLASSROOM_LAST_TEACHER otherwise).
    addClassroomStaff($this->classroom, $this->owner, ClassroomStaffRole::Teacher);
    [, $seat] = seatWithProject($this);

    $this->actingAs($this->teacher, 'web')->postJson("/api/v1/app/workspaces/{$this->host->id}/leave")->assertNoContent();

    expect($seat->roleOf($this->teacher))->toBeNull()
        ->and(AuditEvent::query()->where('action', 'classroom.staff_removed')->sole()->metadata['reason'])->toBe('left_host');
});

test('regression: a teacher demoted to viewer loses its seats; a mentor demoted to viewer keeps them', function (): void {
    // A second teacher, so the class keeps one (CLASSROOM_LAST_TEACHER otherwise).
    addClassroomStaff($this->classroom, $this->owner, ClassroomStaffRole::Teacher);
    $mentor = User::factory()->create();
    addWorkspaceMember($this->host, $mentor, WorkspaceRole::Member);
    addClassroomStaff($this->classroom, $mentor, ClassroomStaffRole::Mentor);
    [, $seat] = seatWithProject($this);
    $teacherMembership = WorkspaceMember::query()->where('workspace_id', $this->host->id)->where('user_id', $this->teacher->id)->sole();
    $mentorMembership = WorkspaceMember::query()->where('workspace_id', $this->host->id)->where('user_id', $mentor->id)->sole();

    $this->actingAs($this->owner, 'web')->patchJson("/api/v1/app/workspaces/{$this->host->id}/members/{$teacherMembership->id}", ['role' => 'viewer'])->assertOk();
    $this->actingAs($this->owner, 'web')->patchJson("/api/v1/app/workspaces/{$this->host->id}/members/{$mentorMembership->id}", ['role' => 'viewer'])->assertOk();

    expect($seat->roleOf($this->teacher))->toBeNull()
        ->and($seat->roleOf($mentor))->toBe(WorkspaceRole::Viewer)
        ->and($this->classroom->staffRoleOf($mentor))->toBe(ClassroomStaffRole::Mentor)
        ->and(AuditEvent::query()->where('action', 'classroom.staff_removed')->sole()->metadata['reason'])->toBe('demoted_in_host');
});

test('regression: a teacher who deletes the account leaves no seat access behind', function (): void {
    // A second teacher, so the class keeps one (CLASSROOM_LAST_TEACHER otherwise).
    addClassroomStaff($this->classroom, $this->owner, ClassroomStaffRole::Teacher);
    [, $seat] = seatWithProject($this);

    app(DeleteAccountAction::class)->handle($this->teacher);

    expect(WorkspaceMember::query()->where('workspace_id', $seat->id)->where('user_id', $this->teacher->id)->exists())->toBeFalse()
        ->and(ClassroomStaff::query()->where('classroom_id', $this->classroom->id)->pluck('user_id')->all())->toBe([$this->owner->id])
        ->and($seat->roleOf($this->owner))->toBe(WorkspaceRole::Viewer);
});

test('regression: a seat without a profile runs on the class seat defaults, not the team defaults', function (): void {
    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update(['classroom_seat_limit_profile_id' => null]);
    $participant = User::factory()->create();
    $seat = seatAccessJoin($this, $participant);

    $limits = app(PilotRuntimeLimitService::class)->limitsFor($seat);

    expect($seat->limit_profile_id)->toBeNull()
        ->and($limits->max_projects)->toBe(2)
        ->and($limits->max_active_containers)->toBe(1)
        ->and($limits->max_active_deployments)->toBe(1)
        ->and($limits->max_memory_mb)->toBe(256)
        ->and($limits->max_cpu_millis)->toBe(500)
        ->and($limits->max_builds_per_hour)->toBe(4)
        ->and($limits->idle_sleep_minutes)->toBe(10)
        ->and($limits->max_databases)->toBe(0)
        ->and($limits->max_buckets)->toBe(0)
        ->and($limits->max_valkeys)->toBe(0)
        ->and($limits->max_custom_domains)->toBe(0)
        ->and($limits->max_worker_containers)->toBe(0)
        ->and($limits->max_schedules)->toBe(0);

    $this->actingAs($participant, 'web')
        ->getJson("/api/v1/app/pilot-limits?workspace_id={$seat->id}")
        ->assertOk()
        ->assertJsonPath('data.quotas.max_projects_per_user', 2)
        ->assertJsonPath('data.quotas.max_active_containers', 1)
        ->assertJsonPath('data.quotas.max_databases', 0)
        ->assertJsonPath('data.project_idle_sleep_minutes', 10);
});

test('regression: the null fields of a seat profile follow the class seat defaults, its own values win', function (): void {
    config(['sakala.databases.default_max_count' => 5, 'sakala.project.max_builds_per_hour' => 50]);
    $seatProfile = LimitProfile::query()->findOrFail(LimitProfile::query()->findOrFail($this->host->limit_profile_id)->classroom_seat_limit_profile_id);
    $seatProfile->update(['max_projects' => 3, 'max_active_containers' => null, 'max_memory_mb' => null, 'max_databases' => null, 'max_builds_per_hour' => null, 'idle_sleep_minutes' => null]);
    $seat = seatAccessJoin($this, User::factory()->create());

    $limits = app(PilotRuntimeLimitService::class)->limitsFor($seat->refresh());

    expect($limits->max_projects)->toBe(3)
        ->and($limits->max_active_containers)->toBe(1)
        ->and($limits->max_memory_mb)->toBe(256)
        ->and($limits->max_databases)->toBe(0)
        ->and($limits->max_builds_per_hour)->toBe(4)
        ->and($limits->idle_sleep_minutes)->toBe(10)
        ->and($limits->profile_source)->toBe(LimitProfileSource::Classroom);
});

test('regression: an admin detaching a seat profile falls back to the class seat profile, then to the seat defaults', function (): void {
    $seat = seatAccessJoin($this, User::factory()->create());
    $classSeatProfile = $seat->limit_profile_id;
    $other = LimitProfile::factory()->create();
    $assign = app(AssignLimitProfileAction::class);

    $assign->handle(null, $seat, $other, 'uji');
    expect($seat->refresh()->limit_profile_source)->toBe(LimitProfileSource::Admin);

    $assign->handle(null, $seat, null, 'lepas');
    expect($seat->refresh()->limit_profile_id)->toBe($classSeatProfile)
        ->and($seat->limit_profile_source)->toBe(LimitProfileSource::Classroom);

    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update(['classroom_seat_limit_profile_id' => null]);
    $assign->handle(null, $seat, $other, 'uji');
    $assign->handle(null, $seat, null, 'lepas');

    expect($seat->refresh()->limit_profile_id)->toBeNull()
        ->and(app(PilotRuntimeLimitService::class)->limitsFor($seat)->max_active_containers)->toBe(1);
});

test('regression: an idle seat project sleeps after 10 minutes even while the global idle sleep is off', function (): void {
    config(['sakala.project.idle_sleep_minutes' => 0]);
    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update(['classroom_seat_limit_profile_id' => null]);
    $participant = User::factory()->create();
    $seat = seatAccessJoin($this, $participant);
    $node = idleSleepNode();
    [$seatProject] = idleSleepProject($node, ['workspace_id' => $seat->id, 'last_request_at' => now()->subMinutes(11)], owner: $participant);
    [$teamProject] = idleSleepProject($node, ['workspace_id' => teamWorkspace(User::factory()->create())->id, 'last_request_at' => now()->subHours(3)]);

    $this->artisan('projects:sleep-idle')->expectsOutputToContain('Asked 1 idle project(s) to sleep.');

    expect(AgentCommand::query()->where('type', AgentCommandType::SleepProject)->pluck('project_id')->all())->toBe([$seatProject->id])
        ->and(AgentCommand::query()->where('project_id', $teamProject->id)->exists())->toBeFalse();
});

test('regression: deleting a participant account deletes its seat, its projects, and ends the enrollment without the student number', function (): void {
    $this->classroom->update(['asks_student_number' => true]);
    $participant = User::factory()->create(['name' => 'Andi Peserta']);
    $this->actingAs($participant, 'web')
        ->postJson("/api/v1/app/classroom-invites/{$this->token}/accept", ['student_number' => '2311102'])
        ->assertCreated();
    $enrollment = ClassroomEnrollment::query()->where('user_id', $participant->id)->sole();
    $seat = Workspace::query()->findOrFail($enrollment->seat_workspace_id);
    $project = Project::factory()->inWorkspace($seat, $participant)->create();
    EnvironmentVariable::factory()->for($project)->create(['is_secret' => true, 'encrypted_value' => 'rahasia']);

    expect($seat->name)->not->toContain('Andi');

    app(DeleteAccountAction::class)->handle($participant);

    $enrollment->refresh();
    expect(Workspace::query()->whereKey($seat->id)->exists())->toBeFalse()
        ->and(Project::withTrashed()->whereKey($project->id)->value('workspace_id'))->toBeNull()
        ->and(Project::withTrashed()->whereKey($project->id)->first()?->trashed())->toBeTrue()
        ->and(EnvironmentVariable::query()->where('project_id', $project->id)->exists())->toBeFalse()
        ->and($enrollment->status)->toBe(ClassroomEnrollmentStatus::Ended)
        ->and($enrollment->student_number)->toBeNull()
        ->and($enrollment->user_id)->toBeNull()
        ->and($enrollment->seat_workspace_id)->toBeNull()
        ->and(AuditEvent::query()->where('action', 'classroom.enrollment_ended')->sole()->metadata)->toMatchArray(['enrollment_id' => $enrollment->id, 'reason' => 'account_deleted']);

    // The place is free again, and the teacher sees no orphan seat.
    $this->actingAs($this->teacher, 'web')
        ->getJson("/api/v1/app/classrooms/{$this->classroom->id}")
        ->assertJsonPath('data.participants_count', 0);
    expect(collect($this->actingAs($this->teacher, 'web')->getJson('/api/v1/app/workspaces')->json('data'))->pluck('type'))->not->toContain('class_seat');
});

test('regression: the account export lists the class enrollments with the student number', function (): void {
    $this->classroom->update(['asks_student_number' => true]);
    $participant = User::factory()->create();
    $this->actingAs($participant, 'web')
        ->postJson("/api/v1/app/classroom-invites/{$this->token}/accept", ['student_number' => '2311-7'])
        ->assertCreated();

    $this->actingAs($participant, 'web')
        ->getJson('/api/v1/auth/account/export')
        ->assertOk()
        ->assertJsonPath('data.account.classroom_enrollments.0.classroom_id', $this->classroom->id)
        ->assertJsonPath('data.account.classroom_enrollments.0.classroom_name', 'Pemrograman Web A')
        ->assertJsonPath('data.account.classroom_enrollments.0.status', 'active')
        ->assertJsonPath('data.account.classroom_enrollments.0.student_number', '2311-7');
});
