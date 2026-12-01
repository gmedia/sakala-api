<?php

declare(strict_types=1);

use App\Actions\Auth\DeleteAccountAction;
use App\Enums\ClassroomStaffRole;
use App\Enums\WorkspaceRole;
use App\Exceptions\Classroom\ClassroomLastTeacherException;
use App\Models\AuditEvent;
use App\Models\ClassroomEnrollment;
use App\Models\ClassroomStaff;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

// Managing a class's teachers and mentors, and the rule that a class always
// keeps a teacher (ADR-026, slice A2).

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.learn.enabled' => true]);
    Notification::fake();

    $this->owner = User::factory()->create();
    $this->teacher = User::factory()->create(['name' => 'Bu Rani']);
    $this->host = learnHost($this->owner);
    $this->teacherMembership = addWorkspaceMember($this->host, $this->teacher, WorkspaceRole::Member);
    $this->classroom = learnClassroom($this->teacher, $this->host);
    $this->token = learnJoinToken($this->teacher, $this->classroom);

    $this->participant = User::factory()->create();
    $this->actingAs($this->participant, 'web')->postJson("/api/v1/app/classroom-invites/{$this->token}/accept")->assertCreated();
    $this->seat = Workspace::query()->findOrFail(ClassroomEnrollment::query()->where('user_id', $this->participant->id)->value('seat_workspace_id'));
    $this->project = Project::factory()->inWorkspace($this->seat, $this->participant)->create();
});

function staffUrl(object $test, ?ClassroomStaff $staff = null): string
{
    return "/api/v1/app/classrooms/{$test->classroom->id}/staff".($staff === null ? '' : "/{$staff->id}");
}

function addStaff(object $test, User $user, string $role, ?User $as = null): TestResponse
{
    return $test->actingAs($as ?? $test->teacher, 'web')->postJson(staffUrl($test), ['user_id' => $user->id, 'role' => $role]);
}

function staffRowOf(object $test, User $user): ClassroomStaff
{
    return ClassroomStaff::query()->where('classroom_id', $test->classroom->id)->where('user_id', $user->id)->sole();
}

test('the staff endpoints answer 404 while the flag is off', function (): void {
    config(['sakala.learn.enabled' => false]);
    $row = staffRowOf($this, $this->teacher);
    $this->actingAs($this->teacher, 'web');

    $this->getJson(staffUrl($this))->assertNotFound();
    $this->postJson(staffUrl($this), ['user_id' => $this->owner->id, 'role' => 'mentor'])->assertNotFound();
    $this->patchJson(staffUrl($this, $row), ['role' => 'mentor'])->assertNotFound();
    $this->deleteJson(staffUrl($this, $row))->assertNotFound();
});

test('a teacher adds a mentor from the host, who reads every seat at once and never a secret', function (): void {
    $mentor = User::factory()->create(['name' => 'Mas Dimas']);
    addWorkspaceMember($this->host, $mentor, WorkspaceRole::Viewer);

    addStaff($this, $mentor, 'mentor')
        ->assertCreated()
        ->assertJsonPath('data.role', 'mentor')
        ->assertJsonPath('data.user.id', $mentor->id)
        ->assertJsonPath('data.user.name', 'Mas Dimas')
        ->assertJsonMissingPath('data.user.email');

    expect($this->seat->roleOf($mentor))->toBe(WorkspaceRole::Viewer)
        ->and(AuditEvent::query()->where('action', 'classroom.staff_added')->sole()->metadata)
        ->toBe(['host_workspace_id' => $this->host->id, 'member_user_id' => $mentor->id, 'role' => 'mentor']);

    $this->actingAs($mentor, 'web')->getJson("/api/v1/app/projects/{$this->project->id}")->assertOk();
    $this->actingAs($mentor, 'web')->patchJson("/api/v1/app/projects/{$this->project->id}", ['name' => 'Diubah'])->assertForbidden();

    // A seat made after the mentor joined the staff has them too.
    $late = User::factory()->create();
    $this->actingAs($late, 'web')->postJson("/api/v1/app/classroom-invites/{$this->token}/accept")->assertCreated();

    expect(Workspace::query()->findOrFail(ClassroomEnrollment::query()->where('user_id', $late->id)->value('seat_workspace_id'))->roleOf($mentor))->toBe(WorkspaceRole::Viewer);
});

test('staff list teachers first, without email addresses, for teachers and mentors', function (): void {
    $mentor = User::factory()->create();
    addWorkspaceMember($this->host, $mentor, WorkspaceRole::Member);
    addStaff($this, $mentor, 'mentor')->assertCreated();
    addStaff($this, $this->owner, 'teacher')->assertCreated();

    $response = $this->actingAs($mentor, 'web')->getJson(staffUrl($this))->assertOk();

    expect(array_column($response->json('data'), 'role'))->toBe(['teacher', 'teacher', 'mentor'])
        ->and($response->getContent())->not->toContain($mentor->email);
});

test('a teacher must be an owner or member of the host; a mentor any member; nobody from outside', function (): void {
    $viewer = User::factory()->create();
    addWorkspaceMember($this->host, $viewer, WorkspaceRole::Viewer);
    $outsider = User::factory()->create();

    addStaff($this, $viewer, 'teacher')->assertStatus(422)->assertJsonPath('code', 'CLASSROOM_STAFF_NOT_ELIGIBLE');
    addStaff($this, $outsider, 'mentor')->assertStatus(422)->assertJsonPath('code', 'CLASSROOM_STAFF_NOT_ELIGIBLE');
    $this->actingAs($this->teacher, 'web')->postJson(staffUrl($this), ['user_id' => 999999, 'role' => 'mentor'])->assertStatus(422)->assertJsonPath('code', 'CLASSROOM_STAFF_NOT_ELIGIBLE');
    $this->actingAs($this->teacher, 'web')->postJson(staffUrl($this), ['user_id' => $viewer->id, 'role' => 'admin'])->assertStatus(422)->assertJsonValidationErrors('role');

    addStaff($this, $viewer, 'mentor')->assertCreated();
    addStaff($this, $viewer, 'mentor')->assertStatus(409)->assertJsonPath('code', 'CLASSROOM_ALREADY_STAFF');

    // A mentor who is a viewer of the host cannot become a teacher.
    $this->actingAs($this->teacher, 'web')->patchJson(staffUrl($this, staffRowOf($this, $viewer)), ['role' => 'teacher'])
        ->assertStatus(422)->assertJsonPath('code', 'CLASSROOM_STAFF_NOT_ELIGIBLE');

    expect($this->seat->roleOf($outsider))->toBeNull();
});

test('participants, mentors, host members who are not staff, and staff outside the host manage no staff', function (): void {
    $mentor = User::factory()->create();
    addWorkspaceMember($this->host, $mentor, WorkspaceRole::Member);
    addStaff($this, $mentor, 'mentor')->assertCreated();
    $hostOwnerNotStaff = $this->owner;
    $formerTeacher = User::factory()->create();
    addClassroomStaff($this->classroom, $formerTeacher, ClassroomStaffRole::Teacher);
    $candidate = User::factory()->create();
    addWorkspaceMember($this->host, $candidate, WorkspaceRole::Member);
    $row = staffRowOf($this, $this->teacher);

    foreach ([$this->participant, $mentor, $hostOwnerNotStaff, $formerTeacher] as $user) {
        addStaff($this, $candidate, 'mentor', $user)->assertForbidden();
        $this->actingAs($user, 'web')->patchJson(staffUrl($this, $row), ['role' => 'mentor'])->assertForbidden();
        $this->actingAs($user, 'web')->deleteJson(staffUrl($this, $row))->assertForbidden();
    }

    // Participants and host members who are not staff do not read the staff list either.
    $this->actingAs($this->participant, 'web')->getJson(staffUrl($this))->assertForbidden();
    $this->actingAs($hostOwnerNotStaff, 'web')->getJson(staffUrl($this))->assertForbidden();

    expect(ClassroomStaff::query()->where('user_id', $candidate->id)->exists())->toBeFalse();
});

test('a staff row of another class is a 404 here', function (): void {
    $otherTeacher = User::factory()->create();
    $other = learnClassroom($otherTeacher, learnHost($otherTeacher));
    $foreign = ClassroomStaff::query()->where('classroom_id', $other->id)->sole();

    $this->actingAs($this->teacher, 'web')->deleteJson(staffUrl($this, $foreign))->assertNotFound();
    $this->actingAs($this->teacher, 'web')->patchJson(staffUrl($this, $foreign), ['role' => 'mentor'])->assertNotFound();

    expect(ClassroomStaff::query()->whereKey($foreign->id)->exists())->toBeTrue();
});

test('removing staff ends their seat access at once and keeps their own seat when they also take part', function (): void {
    addStaff($this, $this->owner, 'teacher')->assertCreated();
    // The owner tries the class as a participant: they own that seat.
    $this->actingAs($this->owner, 'web')->postJson("/api/v1/app/classroom-invites/{$this->token}/accept")->assertCreated();
    $ownSeat = Workspace::query()->findOrFail(ClassroomEnrollment::query()->where('user_id', $this->owner->id)->value('seat_workspace_id'));

    $this->actingAs($this->teacher, 'web')->deleteJson(staffUrl($this, staffRowOf($this, $this->owner)))->assertNoContent();

    expect($this->seat->roleOf($this->owner))->toBeNull()
        ->and($ownSeat->roleOf($this->owner))->toBe(WorkspaceRole::Owner)
        ->and(AuditEvent::query()->where('action', 'classroom.staff_removed')->sole()->metadata['reason'])->toBe('removed_by_teacher');
    $this->actingAs($this->owner, 'web')->getJson("/api/v1/app/projects/{$this->project->id}")->assertForbidden();
});

test('the last teacher can be neither removed nor made a mentor; with a second teacher both work', function (): void {
    $row = staffRowOf($this, $this->teacher);
    $this->actingAs($this->teacher, 'web');

    $this->deleteJson(staffUrl($this, $row))->assertStatus(409)->assertJsonPath('code', 'CLASSROOM_LAST_TEACHER')->assertJsonPath('classroom_ids', [$this->classroom->id]);
    $this->patchJson(staffUrl($this, $row), ['role' => 'mentor'])->assertStatus(409)->assertJsonPath('code', 'CLASSROOM_LAST_TEACHER');

    addStaff($this, $this->owner, 'teacher')->assertCreated();

    $this->patchJson(staffUrl($this, $row), ['role' => 'mentor'])->assertOk()->assertJsonPath('data.role', 'mentor');
    expect($this->seat->roleOf($this->teacher))->toBe(WorkspaceRole::Viewer);

    // Now a mentor, the former teacher may no longer manage staff.
    $this->actingAs($this->teacher, 'web')->deleteJson(staffUrl($this, $row))->assertForbidden();
    $this->actingAs($this->owner, 'web')->deleteJson(staffUrl($this, $row))->assertNoContent();

    expect($this->seat->roleOf($this->teacher))->toBeNull()
        ->and(AuditEvent::query()->where('action', 'classroom.staff_role_changed')->sole()->metadata)->toMatchArray(['from' => 'teacher', 'to' => 'mentor']);
});

test('the last teacher cannot leave the host, be removed from it, or be demoted to viewer there', function (): void {
    $membership = $this->teacherMembership;

    $this->actingAs($this->teacher, 'web')->postJson("/api/v1/app/workspaces/{$this->host->id}/leave")
        ->assertStatus(409)->assertJsonPath('code', 'CLASSROOM_LAST_TEACHER')->assertJsonPath('classroom_ids', [$this->classroom->id]);
    $this->actingAs($this->owner, 'web')->deleteJson("/api/v1/app/workspaces/{$this->host->id}/members/{$membership->id}")
        ->assertStatus(409)->assertJsonPath('code', 'CLASSROOM_LAST_TEACHER');
    $this->actingAs($this->owner, 'web')->patchJson("/api/v1/app/workspaces/{$this->host->id}/members/{$membership->id}", ['role' => 'viewer'])
        ->assertStatus(409)->assertJsonPath('code', 'CLASSROOM_LAST_TEACHER');

    // Nothing changed: still a member, still the teacher, still a viewer of the seat.
    expect(WorkspaceMember::query()->whereKey($membership->id)->value('role'))->toBe(WorkspaceRole::Member)
        ->and($this->classroom->staffRoleOf($this->teacher))->toBe(ClassroomStaffRole::Teacher)
        ->and($this->seat->roleOf($this->teacher))->toBe(WorkspaceRole::Viewer);

    // Promoting a member stays possible, and a mentor stays a mentor when demoted.
    $this->actingAs($this->owner, 'web')->patchJson("/api/v1/app/workspaces/{$this->host->id}/members/{$membership->id}", ['role' => 'owner'])->assertOk();
});

test('the last teacher cannot delete the account until another teacher is added', function (): void {
    expect(fn () => app(DeleteAccountAction::class)->handle($this->teacher))->toThrow(ClassroomLastTeacherException::class);
    expect(User::query()->whereKey($this->teacher->id)->exists())->toBeTrue();

    $this->actingAs($this->teacher, 'web')->deleteJson('/api/v1/auth/account', ['email' => $this->teacher->email, 'current_password' => 'password'])
        ->assertStatus(409)->assertJsonPath('code', 'CLASSROOM_LAST_TEACHER');

    addStaff($this, $this->owner, 'teacher')->assertCreated();
    app(DeleteAccountAction::class)->handle($this->teacher);

    expect($this->classroom->staff()->pluck('user_id')->all())->toBe([$this->owner->id])
        ->and($this->seat->roleOf($this->owner))->toBe(WorkspaceRole::Viewer);
});

test('an empty class can be deleted by its last teacher, who can then leave', function (): void {
    $otherClass = learnClassroom($this->teacher, $this->host, ['name' => 'Kelas Kosong']);
    addStaff($this, $this->owner, 'teacher')->assertCreated();

    $this->actingAs($this->teacher, 'web')->postJson("/api/v1/app/workspaces/{$this->host->id}/leave")
        ->assertStatus(409)->assertJsonPath('classroom_ids', [$otherClass->id]);

    $this->actingAs($this->teacher, 'web')->deleteJson("/api/v1/app/classrooms/{$otherClass->id}")->assertNoContent();
    $this->actingAs($this->teacher, 'web')->postJson("/api/v1/app/workspaces/{$this->host->id}/leave")->assertNoContent();
});
