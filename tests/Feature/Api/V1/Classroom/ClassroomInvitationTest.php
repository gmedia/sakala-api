<?php

declare(strict_types=1);

use App\Actions\Auth\DeleteAccountAction;
use App\Actions\Classroom\ImportClassroomRosterAction;
use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\ClassroomStaffRole;
use App\Enums\OAuthProvider;
use App\Enums\WorkspaceRole;
use App\Exceptions\Classroom\ClassroomFullException;
use App\Models\AuditEvent;
use App\Models\ClassroomEnrollment;
use App\Models\OAuthAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\Classroom\ClassroomInvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

// Accepting class invitations, resending and revoking them, the sweep, and
// the roster staff read (ADR-026, slice A2).

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.learn.enabled' => true]);
    Notification::fake();

    $this->teacher = User::factory()->create(['name' => 'Bu Rani']);
    $this->host = learnHost($this->teacher);
    $this->classroom = learnClassroom($this->teacher, $this->host, ['asks_student_number' => true]);
    $this->tokens = learnInvite($this->teacher, $this->classroom, "nama,email,nim\nAni Lestari,ani@kampus.example.test,A11.001\nBudi,budi@kampus.example.test,\n");
});

function acceptInvitation(object $test, User $user, string $token, array $body = []): TestResponse
{
    return $test->actingAs($user, 'web')->postJson("/api/v1/app/classroom-invites/{$token}/accept", $body);
}

function invitationOf(string $email): ClassroomEnrollment
{
    return ClassroomEnrollment::query()->where('invited_email', $email)->sole();
}

function participantsUrl(object $test): string
{
    return "/api/v1/app/classrooms/{$test->classroom->id}/participants";
}

test('the invitation endpoints answer 404 while the flag is off', function (): void {
    config(['sakala.learn.enabled' => false]);
    $invitation = invitationOf('ani@kampus.example.test');
    $this->actingAs($this->teacher, 'web');

    $this->getJson(participantsUrl($this))->assertNotFound();
    $this->postJson("/api/v1/app/classrooms/{$this->classroom->id}/invitations/{$invitation->id}/resend")->assertNotFound();
    $this->deleteJson("/api/v1/app/classrooms/{$this->classroom->id}/invitations/{$invitation->id}")->assertNotFound();
    $this->getJson("/api/v1/public/classroom-invites/{$this->tokens['ani@kampus.example.test']}")->assertNotFound()->assertJsonMissingPath('code');
    acceptInvitation($this, User::factory()->create(), $this->tokens['ani@kampus.example.test'])->assertNotFound()->assertJsonMissingPath('code');
});

test('an invitation reads like a class link, without the invited name, address, or student number', function (): void {
    $response = $this->getJson("/api/v1/public/classroom-invites/{$this->tokens['ani@kampus.example.test']}")->assertOk();

    expect($response->json('data'))->toBe([
        'classroom_name' => 'Pemrograman Web A',
        'host_name' => $this->host->name,
        'teacher_names' => ['Bu Rani'],
        'asks_student_number' => true,
        'kind' => 'invitation',
        'expires_at' => now()->addDays(14)->toAtomString(),
        'student_number_provided' => true,
    ])->and($response->getContent())->not->toContain('ani@kampus')
        ->and($response->getContent())->not->toContain('Ani Lestari')
        ->and($response->getContent())->not->toContain('A11.001');
});

test('regression: an invitation says whether its CSV row gave a student number, so the join page asks only when needed', function (): void {
    $show = fn (string $token) => $this->getJson("/api/v1/public/classroom-invites/{$token}")->assertOk();

    // Ani's row has a number, Budi's an empty cell; a class link cannot tell.
    $show($this->tokens['ani@kampus.example.test'])->assertJsonPath('data.student_number_provided', true);
    $show($this->tokens['budi@kampus.example.test'])->assertJsonPath('data.student_number_provided', false);
    $show(learnJoinToken($this->teacher, $this->classroom))
        ->assertJsonPath('data.kind', 'link')
        ->assertJsonPath('data.student_number_provided', null);
});

test('regression: a typed student number that differs from the CSV is ignored, not refused, and the response shows the one kept', function (): void {
    $student = User::factory()->create();

    // Refusing only on a mismatch would let a token holder test numbers.
    acceptInvitation($this, $student, $this->tokens['ani@kampus.example.test'], ['student_number' => 'X99.999'])
        ->assertCreated()
        ->assertJsonPath('data.student_number', 'A11.001');

    expect(invitationOf('ani@kampus.example.test')->student_number)->toBe('A11.001')
        ->and(ClassroomEnrollment::query()->where('student_number', 'X99.999')->exists())->toBeFalse();
});

test('an account with another address accepts the invitation, and the teacher sees which account took the row', function (): void {
    $student = User::factory()->create(['name' => 'Ani dari GitHub', 'username' => 'ani-gh', 'email' => 'ani.pribadi@example.test']);
    OAuthAccount::factory()->create(['user_id' => $student->id, 'provider' => OAuthProvider::Github, 'provider_username' => 'anilestari']);

    acceptInvitation($this, $student, $this->tokens['ani@kampus.example.test'], ['student_number' => 'DIABAIKAN'])
        ->assertCreated()
        ->assertJsonPath('data.source', 'csv')
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.student_number', 'A11.001');

    $invitation = invitationOf('ani@kampus.example.test');
    $seat = Workspace::query()->findOrFail($invitation->seat_workspace_id);

    expect($invitation->status)->toBe(ClassroomEnrollmentStatus::Active)
        ->and($invitation->user_id)->toBe($student->id)
        ->and($invitation->invite_token_hash)->toBeNull()
        ->and($seat->roleOf($student))->toBe(WorkspaceRole::Owner)
        ->and($seat->roleOf($this->teacher))->toBe(WorkspaceRole::Viewer)
        ->and(AuditEvent::query()->where('action', 'classroom.joined')->sole()->metadata['source'])->toBe('csv');

    $row = collect($this->actingAs($this->teacher, 'web')->getJson(participantsUrl($this))->assertOk()->json('data'))
        ->firstWhere('id', $invitation->id);

    expect($row)->toMatchArray([
        'status' => 'active',
        'source' => 'csv',
        'invited_name' => 'Ani Lestari',
        'invited_email' => 'ani@kampus.example.test',
        'student_number' => 'A11.001',
        'seat_workspace_id' => $seat->id,
        'invite_expires_at' => null,
        'account' => ['id' => $student->id, 'name' => 'Ani dari GitHub', 'username' => 'ani-gh', 'github_username' => 'anilestari'],
    ])->and(json_encode($row))->not->toContain('ani.pribadi@example.test');
});

test('an invitation is single use, and an account already in the class cannot take a second row', function (): void {
    $student = User::factory()->create();
    acceptInvitation($this, $student, $this->tokens['ani@kampus.example.test'])->assertCreated();

    acceptInvitation($this, User::factory()->create(), $this->tokens['ani@kampus.example.test'])->assertNotFound()->assertJsonPath('code', 'CLASSROOM_INVITE_INVALID');
    acceptInvitation($this, $student, $this->tokens['budi@kampus.example.test'], ['student_number' => 'B1'])->assertStatus(409)->assertJsonPath('code', 'CLASSROOM_ALREADY_JOINED');

    expect(invitationOf('budi@kampus.example.test')->status)->toBe(ClassroomEnrollmentStatus::Invited);
});

test('a row without a student number asks for one on accepting, when the class asks', function (): void {
    $student = User::factory()->create();

    acceptInvitation($this, $student, $this->tokens['budi@kampus.example.test'])->assertStatus(422)->assertJsonValidationErrors('student_number');
    acceptInvitation($this, $student, $this->tokens['budi@kampus.example.test'], ['student_number' => 'B.002'])->assertCreated()->assertJsonPath('data.student_number', 'B.002');
});

test('an invitation needs a verified account email, checked before the token', function (): void {
    acceptInvitation($this, User::factory()->unverified()->create(), $this->tokens['ani@kampus.example.test'])
        ->assertForbidden()
        ->assertJsonPath('code', 'EMAIL_VERIFICATION_REQUIRED');
});

test('an invitation expires after 14 days: the same answer as a wrong token, and it shows as expired', function (): void {
    $token = $this->tokens['ani@kampus.example.test'];
    $this->travel(14 * 24 * 60 + 1)->minutes();

    $this->getJson("/api/v1/public/classroom-invites/{$token}")->assertNotFound()->assertJsonPath('code', 'CLASSROOM_INVITE_INVALID');
    acceptInvitation($this, User::factory()->create(), $token)->assertNotFound()->assertJsonPath('code', 'CLASSROOM_INVITE_INVALID');
    acceptInvitation($this, User::factory()->create(), str_repeat('x', 43))->assertNotFound()->assertJsonPath('code', 'CLASSROOM_INVITE_INVALID');

    $this->actingAs($this->teacher, 'web')
        ->getJson(participantsUrl($this).'?status=expired')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.status', 'expired');
    $this->getJson(participantsUrl($this).'?status=invited')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/app/classrooms/{$this->classroom->id}")->assertOk()->assertJsonPath('data.invitations_count', 0);
});

test('sending again makes a new token, kills the old one, and limits emails per address', function (): void {
    config(['sakala.learn.invitation_emails_per_address_per_day' => 2]);
    $invitation = invitationOf('ani@kampus.example.test');
    $old = $this->tokens['ani@kampus.example.test'];
    $url = "/api/v1/app/classrooms/{$this->classroom->id}/invitations/{$invitation->id}/resend";
    $this->travel(1)->days();

    $this->actingAs($this->teacher, 'web')->postJson($url)
        ->assertOk()
        ->assertJsonPath('data.status', 'invited')
        ->assertJsonPath('data.invite_expires_at', now()->addDays(14)->toAtomString());

    $new = learnInvitationTokens()['ani@kampus.example.test'];

    expect($new)->not->toBe($old);
    acceptInvitation($this, User::factory()->create(), $old)->assertNotFound()->assertJsonPath('code', 'CLASSROOM_INVITE_INVALID');

    $this->actingAs($this->teacher, 'web')->postJson($url)->assertOk();
    $this->actingAs($this->teacher, 'web')->postJson($url)->assertStatus(429)->assertJsonPath('code', 'CLASSROOM_INVITE_RATE_LIMITED')->assertJsonPath('remaining', 0);

    // Two imported invitations, then two resends to Ani a day later.
    Notification::assertSentOnDemandTimes(ClassroomInvitationNotification::class, 4);
});

test('an expired invitation sent again needs a free place', function (): void {
    $this->travel(14 * 24 * 60 + 1)->minutes();
    $this->host->limitProfile->update(['max_classroom_participants' => 1]);
    $ani = invitationOf('ani@kampus.example.test');
    $budi = invitationOf('budi@kampus.example.test');
    $resend = fn (ClassroomEnrollment $invitation) => $this->actingAs($this->teacher, 'web')
        ->postJson("/api/v1/app/classrooms/{$this->classroom->id}/invitations/{$invitation->id}/resend");

    $resend($ani)->assertOk();
    // The teacher reads this, so it says what a teacher can do, not "ask your teacher".
    $resend($budi)->assertStatus(422)
        ->assertJsonPath('code', 'CLASSROOM_FULL')
        ->assertJsonPath('limit', 1)
        ->assertJsonPath('message', ClassroomFullException::MESSAGE_RESEND);
    expect(ClassroomFullException::MESSAGE_RESEND)->not->toContain('pengajarmu');
    // A live invitation sent again already holds its place.
    $resend($ani)->assertOk();
});

test('revoking an invitation deletes the row and its token, and frees the place', function (): void {
    $invitation = invitationOf('ani@kampus.example.test');

    $this->actingAs($this->teacher, 'web')->deleteJson("/api/v1/app/classrooms/{$this->classroom->id}/invitations/{$invitation->id}")->assertNoContent();

    expect(ClassroomEnrollment::query()->whereKey($invitation->id)->exists())->toBeFalse()
        ->and(AuditEvent::query()->where('action', 'classroom.invitation_revoked')->sole()->metadata)->toBe(['host_workspace_id' => $this->host->id, 'enrollment_id' => $invitation->id]);
    acceptInvitation($this, User::factory()->create(), $this->tokens['ani@kampus.example.test'])->assertNotFound()->assertJsonPath('code', 'CLASSROOM_INVITE_INVALID');
});

test('an accepted row or a row of another class is not an invitation here', function (): void {
    acceptInvitation($this, User::factory()->create(), $this->tokens['ani@kampus.example.test'])->assertCreated();
    $accepted = invitationOf('ani@kampus.example.test');
    $otherTeacher = User::factory()->create();
    $other = learnClassroom($otherTeacher, learnHost($otherTeacher));
    learnInvite($otherTeacher, $other, "nama,email\nX,x@example.test\n");
    $foreign = invitationOf('x@example.test');
    $this->actingAs($this->teacher, 'web');

    $this->postJson("/api/v1/app/classrooms/{$this->classroom->id}/invitations/{$accepted->id}/resend")->assertNotFound();
    $this->deleteJson("/api/v1/app/classrooms/{$this->classroom->id}/invitations/{$accepted->id}")->assertNotFound();
    $this->deleteJson("/api/v1/app/classrooms/{$this->classroom->id}/invitations/{$foreign->id}")->assertNotFound();

    expect(ClassroomEnrollment::query()->whereKey($foreign->id)->exists())->toBeTrue();
});

test('the sweep deletes invitations expired more than 30 days ago, with their personal data, and keeps the rest', function (): void {
    $budi = invitationOf('budi@kampus.example.test');
    acceptInvitation($this, User::factory()->create(), $this->tokens['ani@kampus.example.test'])->assertCreated();
    $this->travel(14 + 30)->days();
    $this->travel(1)->hours();
    learnInvite($this->teacher, $this->classroom, "nama,email\nBaru,baru@example.test\n");

    // Runs whatever the flag says: it only deletes personal data past retention.
    config(['sakala.learn.enabled' => false]);
    $this->artisan('classrooms:prune-invitations')->expectsOutput('Pruned 1 class invitations.')->assertSuccessful();

    expect(ClassroomEnrollment::query()->whereKey($budi->id)->exists())->toBeFalse()
        ->and(ClassroomEnrollment::query()->where('invited_email', 'ani@kampus.example.test')->exists())->toBeTrue()
        ->and(ClassroomEnrollment::query()->where('invited_email', 'baru@example.test')->exists())->toBeTrue()
        ->and(AuditEvent::query()->where('action', 'classroom.invitations_pruned')->sole()->metadata['count'])->toBe(1);

    $this->artisan('classrooms:prune-invitations')->expectsOutput('Pruned 0 class invitations.')->assertSuccessful();
});

test('an invitation expired less than 30 days ago stays, so it can be sent again', function (): void {
    $this->travel(14 + 29)->days();

    $this->artisan('classrooms:prune-invitations')->assertSuccessful();

    expect(ClassroomEnrollment::query()->count())->toBe(2);
});

test('the roster is paginated, filtered by state, and shows student numbers only while the class asks', function (): void {
    $joined = User::factory()->create();
    acceptInvitation($this, $joined, $this->tokens['ani@kampus.example.test'])->assertCreated();
    $this->actingAs($this->teacher, 'web');

    $this->getJson(participantsUrl($this).'?per_page=1')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('meta.per_page', 1)
        ->assertJsonPath('data.0.student_number', 'A11.001');
    $this->getJson(participantsUrl($this).'?status=active')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.account.id', $joined->id);
    $this->getJson(participantsUrl($this).'?status=invited')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.account', null)->assertJsonPath('data.0.joined_at', null);
    $this->getJson(participantsUrl($this).'?status=bogus')->assertStatus(422)->assertJsonValidationErrors('status');
    $this->getJson(participantsUrl($this).'?per_page=101')->assertStatus(422)->assertJsonValidationErrors('per_page');

    $this->classroom->update(['asks_student_number' => false]);

    $this->getJson(participantsUrl($this).'?status=active')->assertOk()->assertJsonPath('data.0.student_number', null);
});

test('teachers and mentors read the roster; participants, host members who are not staff, and staff outside the host do not', function (): void {
    $participant = User::factory()->create();
    acceptInvitation($this, $participant, $this->tokens['ani@kampus.example.test'])->assertCreated();
    $mentor = User::factory()->create();
    addWorkspaceMember($this->host, $mentor, WorkspaceRole::Viewer);
    addClassroomStaff($this->classroom, $mentor, ClassroomStaffRole::Mentor);
    $hostOwner = User::factory()->create();
    addWorkspaceMember($this->host, $hostOwner, WorkspaceRole::Owner);
    $outsideStaff = User::factory()->create();
    addClassroomStaff($this->classroom, $outsideStaff, ClassroomStaffRole::Mentor);

    $this->actingAs($mentor, 'web')->getJson(participantsUrl($this))->assertOk()->assertJsonCount(2, 'data');

    foreach ([$participant, $hostOwner, $outsideStaff] as $user) {
        $this->actingAs($user, 'web')->getJson(participantsUrl($this))->assertForbidden();
    }

    $invitation = invitationOf('budi@kampus.example.test');

    foreach ([$mentor, $participant, $hostOwner] as $user) {
        $this->actingAs($user, 'web')->postJson("/api/v1/app/classrooms/{$this->classroom->id}/invitations/{$invitation->id}/resend")->assertForbidden();
        $this->actingAs($user, 'web')->deleteJson("/api/v1/app/classrooms/{$this->classroom->id}/invitations/{$invitation->id}")->assertForbidden();
    }
});

test('deleting a participant account clears the CSV name and address with the rest of the row', function (): void {
    $participant = User::factory()->create();
    acceptInvitation($this, $participant, $this->tokens['ani@kampus.example.test'])->assertCreated();

    app(DeleteAccountAction::class)->handle($participant);

    $ended = ClassroomEnrollment::query()->where('status', ClassroomEnrollmentStatus::Ended)->sole();

    expect($ended->invited_name)->toBeNull()
        ->and($ended->invited_email)->toBeNull()
        ->and($ended->student_number)->toBeNull()
        ->and($ended->user_id)->toBeNull();

    $this->actingAs($this->teacher, 'web')->getJson(participantsUrl($this).'?status=ended')
        ->assertOk()
        ->assertJsonPath('data.0.status', 'ended')
        ->assertJsonPath('data.0.account', null)
        ->assertJsonPath('data.0.invited_email', null);
});

test('regression: revoking and importing again cannot mail one address more than the per-address limit', function (): void {
    $revoke = fn () => $this->actingAs($this->teacher, 'web')
        ->deleteJson("/api/v1/app/classrooms/{$this->classroom->id}/invitations/".invitationOf('ani@kampus.example.test')->id)
        ->assertNoContent();
    $import = fn () => $this->actingAs($this->teacher, 'web')
        ->post("/api/v1/app/classrooms/{$this->classroom->id}/roster/import", ['file' => rosterUpload("nama,email\nAni,ani@kampus.example.test\n")], ['Accept' => 'application/json']);

    // The beforeEach import mailed Ani once; two more fit in the default 3 per day.
    $revoke();
    $import()->assertOk()->assertJsonPath('data.invited_count', 1);
    $revoke();
    $import()->assertOk()->assertJsonPath('data.invited_count', 1);
    $revoke();
    $import()->assertStatus(429)->assertJsonPath('code', 'CLASSROOM_INVITE_RATE_LIMITED');

    $mailsToAni = collect(Notification::sentNotifications()[AnonymousNotifiable::class] ?? [])
        ->flatMap(fn (array $byClass): array => $byClass[ClassroomInvitationNotification::class] ?? [])
        ->filter(fn (array $sent): bool => $sent['notifiable']->routes['mail'] === 'ani@kampus.example.test')
        ->count();

    expect($mailsToAni)->toBe(3)
        ->and(ClassroomEnrollment::query()->where('invited_email', 'ani@kampus.example.test')->exists())->toBeFalse();
});

test('regression: an import is refused whole when one of its addresses reached its daily limit', function (): void {
    config(['sakala.learn.invitation_emails_per_address_per_day' => 1]);
    $revoke = fn () => $this->actingAs($this->teacher, 'web')
        ->deleteJson("/api/v1/app/classrooms/{$this->classroom->id}/invitations/".invitationOf('ani@kampus.example.test')->id)
        ->assertNoContent();

    $revoke();

    $this->actingAs($this->teacher, 'web')
        ->post("/api/v1/app/classrooms/{$this->classroom->id}/roster/import", ['file' => rosterUpload("nama,email\nAni,ani@kampus.example.test\nBaru,baru@example.test\n")], ['Accept' => 'application/json'])
        ->assertStatus(429)
        ->assertJsonPath('code', 'CLASSROOM_INVITE_RATE_LIMITED');

    expect(ClassroomEnrollment::query()->where('invited_email', 'baru@example.test')->exists())->toBeFalse();
});

test('regression: remaining counts only the addresses below their own limit', function (): void {
    config(['sakala.learn.invitation_emails_per_address_per_day' => 1]);
    $this->actingAs($this->teacher, 'web')
        ->deleteJson("/api/v1/app/classrooms/{$this->classroom->id}/invitations/".invitationOf('ani@kampus.example.test')->id)
        ->assertNoContent();

    $this->actingAs($this->teacher, 'web')
        ->post("/api/v1/app/classrooms/{$this->classroom->id}/roster/import", ['file' => rosterUpload("nama,email\nAni,ani@kampus.example.test\nBaru,baru@example.test\n")], ['Accept' => 'application/json'])
        ->assertStatus(429)
        ->assertJsonPath('remaining', 1);
});

test('regression: revoking invitations is rate limited per account', function (): void {
    config(['sakala.rate_limits.classroom_roster' => 1]);
    $url = fn (string $email): string => "/api/v1/app/classrooms/{$this->classroom->id}/invitations/".invitationOf($email)->id;

    $this->actingAs($this->teacher, 'web')->deleteJson($url('ani@kampus.example.test'))->assertNoContent();
    $this->actingAs($this->teacher, 'web')->deleteJson($url('budi@kampus.example.test'))->assertTooManyRequests();
});

test('regression: an import that fails after counting its emails gives the counts back', function (): void {
    $keys = [
        'classroom-invite:class:'.$this->classroom->id,
        'classroom-invite:all',
        'classroom-invite:address:'.hash('sha256', 'baru@example.test'),
    ];
    $before = array_map(fn (string $key): int => RateLimiter::attempts($key), $keys);

    ClassroomEnrollment::creating(function (): void {
        throw new RuntimeException('database refused the row');
    });

    try {
        expect(fn () => app(ImportClassroomRosterAction::class)->handle($this->teacher, $this->classroom, "nama,email\nBaru,baru@example.test\n"))
            ->toThrow(RuntimeException::class, 'database refused the row');
    } finally {
        ClassroomEnrollment::flushEventListeners();
    }

    expect(array_map(fn (string $key): int => RateLimiter::attempts($key), $keys))->toBe($before)
        ->and(ClassroomEnrollment::query()->where('invited_email', 'baru@example.test')->exists())->toBeFalse();

    // The same import then goes through and counts once.
    app(ImportClassroomRosterAction::class)->handle($this->teacher, $this->classroom, "nama,email\nBaru,baru@example.test\n");

    expect(RateLimiter::attempts($keys[2]))->toBe(1)
        ->and(RateLimiter::attempts($keys[0]))->toBe($before[0] + 1);
});

test('regression: joining through the link with the address of a live invitation uses that invitation, so one place is taken', function (): void {
    $this->host->limitProfile->update(['max_classroom_participants' => 2]);
    $ani = User::factory()->create(['email' => 'Ani@Kampus.example.test']);
    $link = learnJoinToken($this->teacher, $this->classroom);

    // Two invitations hold both places, yet Ani gets in: her invitation is hers.
    acceptInvitation($this, $ani, $link, ['student_number' => 'DIABAIKAN'])
        ->assertCreated()
        ->assertJsonPath('data.source', 'csv')
        ->assertJsonPath('data.student_number', 'A11.001');

    $rows = ClassroomEnrollment::query()->where('classroom_id', $this->classroom->id)->get();

    expect($rows)->toHaveCount(2)
        ->and($rows->where('status', ClassroomEnrollmentStatus::Active)->sole()->user_id)->toBe($ani->id)
        ->and(invitationOf('ani@kampus.example.test')->invite_token_hash)->toBeNull();

    acceptInvitation($this, User::factory()->create(), $this->tokens['ani@kampus.example.test'])->assertNotFound()->assertJsonPath('code', 'CLASSROOM_INVITE_INVALID');
    $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/classrooms/{$this->classroom->id}")
        ->assertOk()
        ->assertJsonPath('data.participants_count', 1)
        ->assertJsonPath('data.invitations_count', 1);
});

test('an unverified or different address joining through the link does not touch the invitation', function (): void {
    $this->host->limitProfile->update(['max_classroom_participants' => 3]);
    $link = learnJoinToken($this->teacher, $this->classroom);

    acceptInvitation($this, User::factory()->create(['email' => 'ani+kelas@kampus.example.test']), $link, ['student_number' => 'X1'])->assertCreated()->assertJsonPath('data.source', 'link');

    expect(invitationOf('ani@kampus.example.test')->status)->toBe(ClassroomEnrollmentStatus::Invited);
});

test('regression: a class counts its expired invitations on read, and they hold no place', function (): void {
    $this->actingAs($this->teacher, 'web');
    $show = fn () => $this->getJson("/api/v1/app/classrooms/{$this->classroom->id}")->assertOk();

    $show()->assertJsonPath('data.invitations_count', 2)->assertJsonPath('data.expired_invitations_count', 0);

    // Nothing is written when an invitation expires; the count follows the clock.
    $this->travel(14 * 24 * 60 + 1)->minutes();
    $show()->assertJsonPath('data.invitations_count', 0)->assertJsonPath('data.expired_invitations_count', 2);

    $this->postJson("/api/v1/app/classrooms/{$this->classroom->id}/invitations/".invitationOf('ani@kampus.example.test')->id.'/resend')->assertOk();
    $show()->assertJsonPath('data.invitations_count', 1)->assertJsonPath('data.expired_invitations_count', 1);

    $this->getJson("/api/v1/app/workspaces/{$this->host->id}/classrooms")
        ->assertOk()
        ->assertJsonPath('data.0.invitations_count', 1)
        ->assertJsonPath('data.0.expired_invitations_count', 1);
});

test('regression: listing classes costs the same queries for one class or many', function (): void {
    $this->host->limitProfile->update(['max_classrooms' => 5]);
    $this->actingAs($this->teacher, 'web');
    $queriesFor = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson("/api/v1/app/workspaces/{$this->host->id}/classrooms")->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $one = $queriesFor();

    foreach (['Kelas B', 'Kelas C', 'Kelas D'] as $name) {
        $classroom = learnClassroom($this->teacher, $this->host, ['name' => $name]);
        learnInvite($this->teacher, $classroom, "nama,email\nX,x.".Str::slug($name)."@example.test\n");
    }

    $this->travel(15)->days();

    $response = $this->getJson("/api/v1/app/workspaces/{$this->host->id}/classrooms")->assertOk()->assertJsonCount(4, 'data');

    expect($queriesFor())->toBe($one)
        ->and(collect($response->json('data'))->sum('expired_invitations_count'))->toBe(5);
});
