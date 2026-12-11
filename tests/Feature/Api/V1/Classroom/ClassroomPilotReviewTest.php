<?php

declare(strict_types=1);

use App\Actions\Assignment\TakeAssignmentSnapshotsAction;
use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\ClassroomStaffRole;
use App\Enums\FeedbackCategory;
use App\Enums\WorkspaceRole;
use App\Models\AuditEvent;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\ClassroomStaff;
use App\Models\Feedback;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

// Regressions from the independent review of PR #240 (ADR-026, slice A6),
// R1 to R6, each reproduced first against the code as it was.

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.learn.enabled' => true]);
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2027-02-01 08:00:00'));

    $this->admin = adminApiAdmin();
    $this->teacher = User::factory()->create(['name' => 'Bu Guru']);
    $this->host = learnHost($this->teacher);
    // Ends 2027-05-01 08:00.
    $this->classroom = learnClassroom($this->teacher, $this->host, ['name' => 'Kelas Kecil']);
    $this->token = learnJoinToken($this->teacher, $this->classroom);
});

test('R1: a teacher cannot undo the admin force-end by moving ends_at', function (): void {
    $this->actingAs($this->admin, 'web')
        ->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/end", ['reason' => 'penyalahgunaan'])
        ->assertOk()
        ->assertJsonPath('data.has_ended', true)
        ->assertJsonPath('data.ended_by_admin_at', '2027-02-01T08:00:00+00:00');

    $this->actingAs($this->teacher, 'web')
        ->patchJson("/api/v1/app/classrooms/{$this->classroom->id}", ['ends_at' => '2027-04-01T08:00:00+00:00', 'name' => 'Nama baru'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'CLASSROOM_ENDED_BY_ADMIN');

    $fresh = Classroom::query()->findOrFail($this->classroom->id);
    expect($fresh->hasEnded())->toBeTrue()
        ->and($fresh->acceptsParticipants())->toBeFalse()
        ->and($fresh->name)->toBe('Kelas Kecil');

    // Other settings still change; so does the teacher's own view of the mark.
    $this->patchJson("/api/v1/app/classrooms/{$this->classroom->id}", ['name' => 'Nama baru'])
        ->assertOk()
        ->assertJsonPath('data.ended_by_admin_at', '2027-02-01T08:00:00+00:00');
});

test('R1: only an admin opens the class again, with a reason in the audit trail', function (): void {
    $this->actingAs($this->admin, 'web')->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/end", ['reason' => 'tutup'])->assertOk();

    $this->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/reopen", ['ends_at' => '2027-04-01T08:00:00+00:00', 'reason' => 'Salah kelas'])
        ->assertOk()
        ->assertJsonPath('data.has_ended', false)
        ->assertJsonPath('data.ended_by_admin_at', null)
        ->assertJsonPath('data.ends_at', '2027-04-01T08:00:00+00:00');

    expect(AuditEvent::query()->where('action', 'classroom.admin_reopened')->sole()->metadata)
        ->toMatchArray(['reason' => 'Salah kelas', 'previous_ends_at' => '2027-02-01T08:00:00+00:00', 'was_ended_by_admin' => true]);

    // The teacher manages the end date again.
    $this->actingAs($this->teacher, 'web')
        ->patchJson("/api/v1/app/classrooms/{$this->classroom->id}", ['ends_at' => '2027-04-15T08:00:00+00:00'])
        ->assertOk();
});

test('R1: reopening needs an ended class, a future date, and a reason', function (): void {
    $url = "/api/v1/admin/classrooms/{$this->classroom->id}/reopen";
    $this->actingAs($this->admin, 'web');

    $this->postJson($url, ['ends_at' => '2027-04-01T08:00:00+00:00', 'reason' => 'x'])->assertStatus(409)->assertJsonPath('code', 'CLASSROOM_NOT_ENDED');
    $this->postJson($url, ['ends_at' => '2027-01-01T08:00:00+00:00', 'reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors(['ends_at']);
    $this->postJson($url, ['ends_at' => '2028-06-01T08:00:00+00:00', 'reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors(['ends_at']);
    $this->postJson($url, ['ends_at' => '2027-04-01T08:00:00+00:00'])->assertUnprocessable()->assertJsonValidationErrors(['reason']);

    expect(AuditEvent::query()->where('action', 'classroom.admin_reopened')->exists())->toBeFalse();
});

test('R1: ending a class that already ended on its own marks it without moving ends_at', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-05-02 08:00:00'));

    $this->actingAs($this->admin, 'web')
        ->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/end", ['reason' => 'kunci'])
        ->assertOk()
        ->assertJsonPath('data.ends_at', '2027-05-01T08:00:00+00:00')
        ->assertJsonPath('data.ended_by_admin_at', '2027-05-02T08:00:00+00:00');

    expect(AuditEvent::query()->where('action', 'classroom.admin_ended')->sole()->metadata['already_ended'])->toBeTrue();

    $this->actingAs($this->teacher, 'web')
        ->patchJson("/api/v1/app/classrooms/{$this->classroom->id}", ['ends_at' => '2027-06-01T08:00:00+00:00'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'CLASSROOM_ENDED_BY_ADMIN');
});

test('R2: revoking the last teacher of a running class clears its link and revokes its invitations', function (): void {
    learnInvite($this->teacher, $this->classroom, "nama,email\nAni,ani@example.test\nBudi,budi@example.test\n");
    $invitationToken = learnInvitationTokens()['ani@example.test'];
    $staff = ClassroomStaff::query()->where('classroom_id', $this->classroom->id)->sole();
    $invitationIds = ClassroomEnrollment::query()->where('status', ClassroomEnrollmentStatus::Invited)->orderBy('id')->pluck('id')->all();

    $this->actingAs($this->admin, 'web')
        ->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/staff/{$staff->id}/revoke", ['reason' => 'pengajar keluar'])
        ->assertOk()
        ->assertJsonPath('data.staff', [])
        ->assertJsonPath('data.invitations_count', 0);

    $fresh = Classroom::query()->findOrFail($this->classroom->id);
    expect($fresh->join_token_hash)->toBeNull()
        ->and($fresh->join_token_encrypted)->toBeNull()
        ->and($fresh->join_expires_at)->toBeNull()
        ->and(ClassroomEnrollment::query()->where('classroom_id', $this->classroom->id)->count())->toBe(0);

    expect(AuditEvent::query()->where('action', 'classroom.admin_staff_revoked')->sole()->metadata)
        ->toMatchArray(['was_last_teacher' => true, 'join_link_revoked' => true, 'revoked_invitation_ids' => $invitationIds]);

    // Neither the old link nor an invitation lets anyone in.
    $late = User::factory()->create();
    $this->actingAs($late, 'web')->postJson("/api/v1/app/classroom-invites/{$this->token}/accept")->assertNotFound()->assertJsonPath('code', 'CLASSROOM_INVITE_INVALID');
    $this->postJson("/api/v1/app/classroom-invites/{$invitationToken}/accept")->assertNotFound()->assertJsonPath('code', 'CLASSROOM_INVITE_INVALID');

    // Appointing a new teacher does not bring the link back; the new teacher makes one.
    $replacement = User::factory()->create();
    addWorkspaceMember($this->host, $replacement, WorkspaceRole::Member);
    $this->actingAs($this->admin, 'web')
        ->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/teachers", ['user_id' => $replacement->id, 'reason' => 'pengganti'])
        ->assertOk();

    expect(Classroom::query()->findOrFail($this->classroom->id)->join_token_hash)->toBeNull();
});

test('R2: revoking a teacher who is not the last one leaves the link and invitations alone', function (): void {
    learnInvite($this->teacher, $this->classroom, "nama,email\nAni,ani@example.test\n");
    $second = User::factory()->create();
    addWorkspaceMember($this->host, $second, WorkspaceRole::Member);
    addClassroomStaff($this->classroom, $second, ClassroomStaffRole::Teacher);
    $staff = ClassroomStaff::query()->where('user_id', $second->id)->sole();

    $this->actingAs($this->admin, 'web')
        ->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/staff/{$staff->id}/revoke", ['reason' => 'x'])
        ->assertOk()
        ->assertJsonPath('data.invitations_count', 1);

    expect(Classroom::query()->findOrFail($this->classroom->id)->join_token_hash)->not->toBeNull()
        ->and(AuditEvent::query()->where('action', 'classroom.admin_staff_revoked')->sole()->metadata)
        ->toMatchArray(['was_last_teacher' => false, 'join_link_revoked' => false, 'revoked_invitation_ids' => []]);
});

test('R3: an admin cannot read the status of the only participant of a class', function (): void {
    learnJoin(User::factory()->create(['name' => 'Satu-satunya']), $this->token);
    learnAssignment($this->teacher, $this->classroom, ['title' => 'Tugas 1', 'due_at' => CarbonImmutable::parse('2027-02-05 17:00:00')]);
    $this->travelTo(CarbonImmutable::parse('2027-02-06 00:00:00'));
    app(TakeAssignmentSnapshotsAction::class)->handle();

    $this->actingAs($this->admin, 'web')
        ->getJson("/api/v1/admin/assignment-snapshots?classroom_id={$this->classroom->id}")
        ->assertOk()
        ->assertJsonPath('data.0.participants_count', 1)
        ->assertJsonPath('data.0.suppressed', true)
        ->assertJsonPath('data.0.counts', null)
        ->assertJsonPath('data.0.submitted_count', null);
});

test('R4: a teacher appointed after the class ended cannot answer its survey', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-06-01 08:00:00'));
    $newcomer = User::factory()->create();
    addWorkspaceMember($this->host, $newcomer, WorkspaceRole::Member);

    $this->actingAs($this->admin, 'web')
        ->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/teachers", ['user_id' => $newcomer->id, 'reason' => 'x'])
        ->assertOk();

    $url = "/api/v1/app/classrooms/{$this->classroom->id}/survey";
    $this->actingAs($newcomer, 'web')->getJson($url)->assertOk()->assertJsonPath('data.eligible', false);
    $this->putJson($url, ['reuse' => 'yes', 'technical_questions' => 'fewer'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'CLASSROOM_SURVEY_NOT_ELIGIBLE');

    // The teacher who taught the class still answers.
    $this->actingAs($this->teacher, 'web')->getJson($url)->assertJsonPath('data.eligible', true);
    $this->putJson($url, ['reuse' => 'yes', 'technical_questions' => 'fewer'])->assertOk();

    expect(Feedback::query()->where('category', FeedbackCategory::LearnPilot)->pluck('user_id')->all())->toBe([$this->teacher->id]);
});

test('R4: a mentor made teacher after the class ended cannot answer either', function (): void {
    $mentor = User::factory()->create();
    addWorkspaceMember($this->host, $mentor, WorkspaceRole::Member);
    $row = addClassroomStaff($this->classroom, $mentor, ClassroomStaffRole::Mentor);
    expect($row->teacher_since)->toBeNull();

    $this->travelTo(CarbonImmutable::parse('2027-06-01 08:00:00'));
    $this->actingAs($this->teacher, 'web')
        ->patchJson("/api/v1/app/classrooms/{$this->classroom->id}/staff/{$row->id}", ['role' => 'teacher'])
        ->assertOk();

    expect(ClassroomStaff::query()->findOrFail($row->id)->teacher_since?->toAtomString())->toBe('2027-06-01T08:00:00+00:00');

    $this->actingAs($mentor, 'web')
        ->putJson("/api/v1/app/classrooms/{$this->classroom->id}/survey", ['reuse' => 'no', 'technical_questions' => 'more'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'CLASSROOM_SURVEY_NOT_ELIGIBLE');
});

test('R5: survey answers are not counted as hosted-pilot feedback', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-06-01 08:00:00'));
    $this->actingAs($this->teacher, 'web')
        ->putJson("/api/v1/app/classrooms/{$this->classroom->id}/survey", ['reuse' => 'no', 'technical_questions' => 'same'])
        ->assertOk();
    Feedback::factory()->create(['category' => FeedbackCategory::Bug]);

    $this->actingAs($this->admin, 'web')
        ->getJson('/api/v1/admin/metrics/pilot-validation?from=2027-05-01T00:00:00Z&to=2027-06-02T00:00:00Z')
        ->assertOk()
        ->assertJsonPath('data.pilot_feedback_count', 1);
});

test('R6: a whitespace-only reason is refused on every admin class change', function (): void {
    $staff = ClassroomStaff::query()->where('classroom_id', $this->classroom->id)->sole();
    $this->actingAs($this->admin, 'web');

    $this->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/end", ['reason' => '   '])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
    $this->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/teachers", ['user_id' => $this->teacher->id, 'reason' => '   '])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
    $this->postJson("/api/v1/admin/classrooms/{$this->classroom->id}/staff/{$staff->id}/revoke", ['reason' => "\t "])->assertUnprocessable()->assertJsonValidationErrors(['reason']);

    expect(Classroom::query()->findOrFail($this->classroom->id)->hasEnded())->toBeFalse()
        ->and(ClassroomStaff::query()->whereKey($staff->id)->exists())->toBeTrue();
});
