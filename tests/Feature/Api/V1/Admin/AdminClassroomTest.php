<?php

declare(strict_types=1);

use App\Actions\Assignment\TakeAssignmentSnapshotsAction;
use App\Enums\ClassroomStaffRole;
use App\Enums\ClassroomStatus;
use App\Enums\WorkspaceRole;
use App\Models\AuditEvent;
use App\Models\Classroom;
use App\Models\ClassroomStaff;
use App\Models\User;
use App\Models\WorkspaceMember;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// Admin tools for classes (ADR-026, slice A6): the list across hosts, ending a
// class, a replacement teacher when the last one cannot be reached, taking
// staff off, and the deadline snapshots across classes. Every change carries
// a reason and lands in the audit trail; no participant is ever listed.

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.learn.enabled' => true]);
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2027-02-01 08:00:00'));

    $this->admin = adminApiAdmin();
    $this->teacher = User::factory()->create(['name' => 'Bu Guru']);
    $this->host = learnHost($this->teacher);
    $this->classroom = learnClassroom($this->teacher, $this->host, ['name' => 'Kelas Web A', 'asks_student_number' => true]);
    $this->participant = User::factory()->create(['name' => 'Ani Peserta']);
    $this->seat = learnJoin($this->participant, learnJoinToken($this->teacher, $this->classroom), 'NIM-ANI-01');

    $this->otherTeacher = User::factory()->create();
    $this->otherHost = learnHost($this->otherTeacher);
    $this->otherClassroom = learnClassroom($this->otherTeacher, $this->otherHost, ['name' => 'Kelas lain']);
});

test('only admins reach the class tools', function (): void {
    $staff = ClassroomStaff::query()->where('classroom_id', $this->classroom->id)->sole();
    $requests = [
        ['get', '/api/v1/admin/classrooms'],
        ['get', "/api/v1/admin/classrooms/{$this->classroom->id}"],
        ['post', "/api/v1/admin/classrooms/{$this->classroom->id}/end"],
        ['post', "/api/v1/admin/classrooms/{$this->classroom->id}/teachers"],
        ['post', "/api/v1/admin/classrooms/{$this->classroom->id}/staff/{$staff->id}/revoke"],
        ['get', '/api/v1/admin/assignment-snapshots'],
        ['get', '/api/v1/admin/assignment-snapshots/totals'],
    ];

    foreach ($requests as [$method, $url]) {
        $this->json($method, $url, ['reason' => 'x', 'user_id' => $this->teacher->id])->assertUnauthorized();
        // Teachers and the host owner are not admins.
        $this->actingAs($this->teacher, 'web')->json($method, $url, ['reason' => 'x', 'user_id' => $this->teacher->id])->assertForbidden();
        $this->app['auth']->forgetGuards();
    }

    expect(Classroom::query()->find($this->classroom->id)->ends_at->isFuture())->toBeTrue()
        ->and(AuditEvent::query()->where('action', 'like', 'classroom.admin_%')->count())->toBe(0);
});

test('admins list classes across hosts with counts and staff, and filter by status, host, and name', function (): void {
    learnAssignment($this->teacher, $this->classroom);
    $this->otherClassroom->update(['status' => ClassroomStatus::Archived]);

    $this->actingAs($this->admin, 'web')
        ->getJson('/api/v1/admin/classrooms')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 2);

    $this->getJson("/api/v1/admin/classrooms?host_workspace_id={$this->host->id}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->classroom->id)
        ->assertJsonPath('data.0.host.id', $this->host->id)
        ->assertJsonPath('data.0.host.name', $this->host->name)
        ->assertJsonPath('data.0.participants_count', 1)
        ->assertJsonPath('data.0.invitations_count', 0)
        ->assertJsonPath('data.0.assignments_count', 1)
        ->assertJsonPath('data.0.snapshots_count', 0)
        ->assertJsonPath('data.0.has_ended', false)
        ->assertJsonPath('data.0.staff.0.role', 'teacher')
        ->assertJsonPath('data.0.staff.0.user.id', $this->teacher->id);

    $this->getJson('/api/v1/admin/classrooms?status=archived')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->otherClassroom->id);
    $this->getJson('/api/v1/admin/classrooms?search=web')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->classroom->id);
    $this->getJson('/api/v1/admin/classrooms?status=closed')->assertUnprocessable()->assertJsonValidationErrors(['status']);
    $this->getJson('/api/v1/admin/classrooms?host_workspace_id=abc')->assertUnprocessable()->assertJsonValidationErrors(['host_workspace_id']);
});

test('the admin class views never carry a participant', function (): void {
    $raw = (string) $this->actingAs($this->admin, 'web')->getJson('/api/v1/admin/classrooms')->assertOk()->getContent()
        .$this->getJson("/api/v1/admin/classrooms/{$this->classroom->id}")->assertOk()->getContent();

    foreach (['NIM-ANI-01', 'Ani Peserta', $this->participant->username, $this->participant->email, $this->seat->id] as $value) {
        expect($raw)->not->toContain($value);
    }
});

test('the class list costs the same number of queries for one class or many', function (): void {
    $this->actingAs($this->admin, 'web');
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/admin/classrooms')->assertOk();

        return count(DB::getQueryLog());
    };

    $two = $count();
    learnClassroom($this->teacher, $this->host, ['name' => 'Kelas Web B']);
    $third = User::factory()->create();
    learnClassroom($third, learnHost($third), ['name' => 'Kelas C']);

    expect($count())->toBe($two);
});

test('ending a class sets ends_at to now, records the reason, and closes the class', function (): void {
    $this->actingAs($this->admin, 'web')
        ->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/end", ['reason' => 'Pengajar tidak bisa dihubungi'])
        ->assertOk()
        ->assertJsonPath('data.has_ended', true)
        ->assertJsonPath('data.ends_at', '2027-02-01T08:00:00+00:00');

    $audit = AuditEvent::query()->where('action', 'classroom.admin_ended')->sole();

    expect($audit->actor_id)->toBe((string) $this->admin->id)
        ->and($audit->subject_id)->toBe($this->classroom->id)
        ->and($audit->metadata['reason'])->toBe('Pengajar tidak bisa dihubungi')
        ->and($audit->metadata['host_workspace_id'])->toBe($this->host->id)
        ->and($audit->metadata['previous_ends_at'])->toBe('2027-05-01T08:00:00+00:00');

    // The class is over for its teacher and anyone joining.
    $this->actingAs($this->teacher, 'web')
        ->postJson("/api/v1/app/classrooms/{$this->classroom->id}/join-link")
        ->assertStatus(409)
        ->assertJsonPath('code', 'CLASSROOM_ARCHIVED');
});

test('ending a class that already ended changes nothing and records nothing', function (): void {
    $this->actingAs($this->admin, 'web')->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/end", ['reason' => 'Pertama'])->assertOk();
    $this->travel(1)->hours();

    $this->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/end", ['reason' => 'Kedua'])
        ->assertOk()
        ->assertJsonPath('data.ends_at', '2027-02-01T08:00:00+00:00');

    expect(AuditEvent::query()->where('action', 'classroom.admin_ended')->count())->toBe(1);
});

test('every admin change needs a reason', function (): void {
    $staff = ClassroomStaff::query()->where('classroom_id', $this->classroom->id)->sole();
    $this->actingAs($this->admin, 'web');

    $this->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/end")->assertUnprocessable()->assertJsonValidationErrors(['reason']);
    $this->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/teachers", ['user_id' => $this->teacher->id])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
    $this->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/teachers", ['reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors(['user_id']);
    $this->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/staff/{$staff->id}/revoke")->assertUnprocessable()->assertJsonValidationErrors(['reason']);

    expect(Classroom::query()->find($this->classroom->id)->hasEnded())->toBeFalse();
});

test('an admin appoints a host member as the replacement teacher, who becomes a viewer of every seat', function (): void {
    $replacement = User::factory()->create();
    addWorkspaceMember($this->host, $replacement, WorkspaceRole::Member);

    $this->actingAs($this->admin, 'web')
        ->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/teachers", ['user_id' => $replacement->id, 'reason' => 'Pengajar pindah tugas'])
        ->assertOk()
        ->assertJsonCount(2, 'data.staff')
        ->assertJsonPath('data.staff.1.user.id', $replacement->id)
        ->assertJsonPath('data.staff.1.role', 'teacher');

    expect(WorkspaceMember::query()->where('workspace_id', $this->seat->id)->where('user_id', $replacement->id)->sole()->role)->toBe(WorkspaceRole::Viewer);

    $audit = AuditEvent::query()->where('action', 'classroom.admin_teacher_appointed')->sole();
    expect($audit->metadata)->toMatchArray(['reason' => 'Pengajar pindah tugas', 'member_user_id' => $replacement->id, 'previous_role' => null]);

    // The old teacher is no longer the last one: the host owner can now remove them from the team.
    $owner = User::factory()->create();
    addWorkspaceMember($this->host, $owner, WorkspaceRole::Owner);
    $member = WorkspaceMember::query()->where('workspace_id', $this->host->id)->where('user_id', $this->teacher->id)->sole();
    $this->actingAs($owner, 'web')->deleteJson("/api/v1/app/workspaces/{$this->host->id}/members/{$member->id}")->assertSuccessful();

    expect(ClassroomStaff::query()->where('classroom_id', $this->classroom->id)->pluck('user_id')->all())->toBe([$replacement->id]);
});

test('a mentor appointed as teacher keeps their row; a teacher appointed again changes nothing', function (): void {
    $mentor = User::factory()->create();
    addWorkspaceMember($this->host, $mentor, WorkspaceRole::Member);
    $row = addClassroomStaff($this->classroom, $mentor, ClassroomStaffRole::Mentor);

    $this->actingAs($this->admin, 'web')
        ->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/teachers", ['user_id' => $mentor->id, 'reason' => 'Naik peran'])
        ->assertOk();

    expect(ClassroomStaff::query()->find($row->id)->role)->toBe(ClassroomStaffRole::Teacher)
        ->and(AuditEvent::query()->where('action', 'classroom.admin_teacher_appointed')->sole()->metadata['previous_role'])->toBe('mentor');

    $this->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/teachers", ['user_id' => $mentor->id, 'reason' => 'Ulang'])->assertOk();

    expect(AuditEvent::query()->where('action', 'classroom.admin_teacher_appointed')->count())->toBe(1);
});

test('the replacement must be an owner or member of the host', function (?WorkspaceRole $role): void {
    $candidate = User::factory()->create();

    if ($role !== null) {
        addWorkspaceMember($this->host, $candidate, $role);
    }

    $this->actingAs($this->admin, 'web')
        ->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/teachers", ['user_id' => $candidate->id, 'reason' => 'Coba'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'CLASSROOM_STAFF_NOT_ELIGIBLE');

    $this->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/teachers", ['user_id' => 999999, 'reason' => 'Coba'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'CLASSROOM_STAFF_NOT_ELIGIBLE');

    expect(ClassroomStaff::query()->where('classroom_id', $this->classroom->id)->count())->toBe(1);
})->with([
    'not a member' => [null],
    'a viewer' => [WorkspaceRole::Viewer],
]);

test('an admin can take the last teacher off, and then that person can leave the team', function (): void {
    $staff = ClassroomStaff::query()->where('classroom_id', $this->classroom->id)->sole();

    // The teacher alone cannot.
    $this->actingAs($this->teacher, 'web')
        ->postJson("/api/v1/app/workspaces/{$this->host->id}/leave")
        ->assertStatus(409);

    $this->actingAs($this->admin, 'web')
        ->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/staff/{$staff->id}/revoke", ['reason' => 'Pengajar keluar dari kampus'])
        ->assertOk()
        ->assertJsonPath('data.staff', []);

    expect(WorkspaceMember::query()->where('workspace_id', $this->seat->id)->where('user_id', $this->teacher->id)->exists())->toBeFalse();

    $audit = AuditEvent::query()->where('action', 'classroom.admin_staff_revoked')->sole();
    expect($audit->metadata)->toMatchArray(['reason' => 'Pengajar keluar dari kampus', 'member_user_id' => $this->teacher->id, 'role' => 'teacher', 'was_last_teacher' => true]);

    // The participant keeps their seat.
    expect(WorkspaceMember::query()->where('workspace_id', $this->seat->id)->where('user_id', $this->participant->id)->sole()->role)->toBe(WorkspaceRole::Owner);
});

test('a staff row of another class is a 404 on revoke', function (): void {
    $foreign = ClassroomStaff::query()->where('classroom_id', $this->otherClassroom->id)->sole();

    $this->actingAs($this->admin, 'web')
        ->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/staff/{$foreign->id}/revoke", ['reason' => 'x'])
        ->assertNotFound();

    expect(ClassroomStaff::query()->whereKey($foreign->id)->exists())->toBeTrue();
});

test('flag off: the admin tools still work, so a class can be sorted out after Learn is switched off', function (): void {
    config(['sakala.learn.enabled' => false]);
    $staff = ClassroomStaff::query()->where('classroom_id', $this->classroom->id)->sole();
    $this->actingAs($this->admin, 'web');

    $this->getJson('/api/v1/admin/classrooms')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson("/api/v1/admin/classrooms/{$this->classroom->id}")->assertOk();
    $this->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/staff/{$staff->id}/revoke", ['reason' => 'Learn dimatikan'])->assertOk();
    $this->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/end", ['reason' => 'Learn dimatikan'])->assertOk();
    $this->getJson('/api/v1/admin/assignment-snapshots')->assertOk();

    // While the app endpoints are gone.
    $this->actingAs($this->otherTeacher, 'web')->getJson("/api/v1/app/classrooms/{$this->otherClassroom->id}")->assertNotFound();
});

test('admins read the snapshots of every class, and their totals, filtered by class or host', function (): void {
    // Five participants in the main class, so its snapshots keep their counts; the other class has none.
    $token = learnJoinToken($this->teacher, $this->classroom);

    for ($i = 2; $i <= 5; $i++) {
        learnJoin(User::factory()->create(), $token, "NIM-{$i}");
    }

    learnAssignment($this->teacher, $this->classroom, ['title' => 'Satu', 'due_at' => CarbonImmutable::parse('2027-02-05 17:00:00')]);
    learnAssignment($this->teacher, $this->classroom, ['title' => 'Dua', 'due_at' => CarbonImmutable::parse('2027-02-06 17:00:00')]);
    learnAssignment($this->otherTeacher, $this->otherClassroom, ['title' => 'Lain', 'due_at' => CarbonImmutable::parse('2027-02-05 17:00:00')]);
    $this->travelTo(CarbonImmutable::parse('2027-02-07 00:00:00'));
    app(TakeAssignmentSnapshotsAction::class)->handle();

    $this->actingAs($this->admin, 'web')
        ->getJson('/api/v1/admin/assignment-snapshots')
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.assignment_title', 'Dua');

    $this->getJson("/api/v1/admin/assignment-snapshots?host_workspace_id={$this->host->id}")->assertOk()->assertJsonCount(2, 'data');
    $this->getJson("/api/v1/admin/assignment-snapshots?classroom_id={$this->otherClassroom->id}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.assignment_title', 'Lain')
        ->assertJsonPath('data.0.suppressed', true)
        ->assertJsonPath('data.0.counts', null);

    // The empty class is suppressed: left out of the sums, counted apart.
    $this->getJson('/api/v1/admin/assignment-snapshots/totals')
        ->assertOk()
        ->assertJsonPath('data.snapshots_count', 2)
        ->assertJsonPath('data.suppressed_snapshots_count', 1)
        ->assertJsonPath('data.classrooms_count', 1)
        // Five participants, once per assignment of their class.
        ->assertJsonPath('data.participants_count', 10)
        ->assertJsonPath('data.counts.not_started', 10)
        ->assertJsonPath('data.submitted_count', 0);

    $this->getJson("/api/v1/admin/assignment-snapshots/totals?classroom_id={$this->otherClassroom->id}")
        ->assertOk()
        ->assertJsonPath('data.snapshots_count', 0)
        ->assertJsonPath('data.suppressed_snapshots_count', 1)
        ->assertJsonPath('data.participants_count', 0);

    $this->getJson('/api/v1/admin/classrooms?host_workspace_id='.$this->host->id)->assertJsonPath('data.0.snapshots_count', 2);
});
