<?php

declare(strict_types=1);

use App\Actions\Auth\DeleteAccountAction;
use App\Actions\Workspace\ChangeWorkspaceMemberRoleAction;
use App\Actions\Workspace\DeleteTeamWorkspaceAction;
use App\Actions\Workspace\InviteToWorkspaceAction;
use App\Actions\Workspace\RemoveWorkspaceMemberAction;
use App\Actions\Workspace\RenameWorkspaceAction;
use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\ClassroomStaffRole;
use App\Enums\LimitProfileSource;
use App\Enums\WorkspaceRole;
use App\Enums\WorkspaceType;
use App\Exceptions\Workspace\LastWorkspaceOwnerException;
use App\Exceptions\Workspace\WorkspaceManagedByClassroomException;
use App\Models\AuditEvent;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\EnvironmentVariable;
use App\Models\LimitProfile;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.learn.enabled' => true]);

    $this->teacher = User::factory()->create(['name' => 'Bu Rani']);
    $this->host = learnHost($this->teacher);
    $this->classroom = learnClassroom($this->teacher, $this->host);
    $this->token = learnJoinToken($this->teacher, $this->classroom);
});

function joinClassroom(object $test, User $user, string $token, array $body = []): TestResponse
{
    return $test->actingAs($user, 'web')->postJson("/api/v1/app/classroom-invites/{$token}/accept", $body);
}

/** The class seat of $user in the test class. */
function seatOf(User $user): Workspace
{
    $id = ClassroomEnrollment::query()->where('user_id', $user->id)->value('seat_workspace_id');

    return Workspace::query()->findOrFail($id);
}

test('every Learn endpoint answers 404 while the flag is off, and pilot-limits says so', function (): void {
    config(['sakala.learn.enabled' => false]);
    $this->actingAs($this->teacher, 'web');
    $classroom = $this->classroom->id;

    $this->getJson("/api/v1/app/workspaces/{$this->host->id}/classrooms")->assertNotFound();
    $this->postJson("/api/v1/app/workspaces/{$this->host->id}/classrooms", ['name' => 'X', 'ends_at' => now()->addMonth()->toAtomString()])->assertNotFound();
    $this->getJson("/api/v1/app/classrooms/{$classroom}")->assertNotFound();
    $this->patchJson("/api/v1/app/classrooms/{$classroom}", ['name' => 'Y'])->assertNotFound();
    $this->postJson("/api/v1/app/classrooms/{$classroom}/join-link")->assertNotFound();
    $this->deleteJson("/api/v1/app/classrooms/{$classroom}/join-link")->assertNotFound();
    $this->getJson("/api/v1/app/classrooms/{$classroom}/join-link")->assertNotFound();
    $this->deleteJson("/api/v1/app/classrooms/{$classroom}")->assertNotFound();
    $this->getJson("/api/v1/public/classroom-invites/{$this->token}")->assertNotFound()->assertJsonMissingPath('code');
    joinClassroom($this, User::factory()->create(), $this->token)->assertNotFound()->assertJsonMissingPath('code');

    $this->actingAs($this->teacher, 'web')
        ->getJson("/api/v1/app/pilot-limits?workspace_id={$this->host->id}")
        ->assertOk()
        ->assertJsonPath('data.learn.enabled', false);

    expect(ClassroomEnrollment::query()->count())->toBe(0);
});

test('pilot-limits tells the Console how many classes a workspace may hold', function (): void {
    $this->actingAs($this->teacher, 'web')
        ->getJson("/api/v1/app/pilot-limits?workspace_id={$this->host->id}")
        ->assertOk()
        ->assertJsonPath('data.learn', ['enabled' => true, 'max_classrooms' => 2, 'current_classrooms_count' => 1]);

    // A personal workspace and a team without a host profile hold none.
    $this->getJson('/api/v1/app/pilot-limits')->assertOk()->assertJsonPath('data.learn.max_classrooms', 0);
    $team = teamWorkspace($this->teacher);
    $this->getJson("/api/v1/app/pilot-limits?workspace_id={$team->id}")->assertOk()->assertJsonPath('data.learn.max_classrooms', 0);
});

test('an owner or member of the host creates a class and becomes its teacher', function (string $role): void {
    $user = User::factory()->create();
    addWorkspaceMember($this->host, $user, WorkspaceRole::from($role));

    $response = $this->actingAs($user, 'web')->postJson("/api/v1/app/workspaces/{$this->host->id}/classrooms", [
        'name' => 'Basis Data B',
        'ends_at' => now()->addMonths(4)->toAtomString(),
        'asks_student_number' => true,
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.name', 'Basis Data B')
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.archive_days', 30)
        ->assertJsonPath('data.asks_student_number', true)
        ->assertJsonPath('data.participants_count', 0)
        ->assertJsonPath('data.max_participants', 10)
        ->assertJsonPath('data.role', 'teacher')
        ->assertJsonPath('data.join_link_expires_at', null);

    $classroom = Classroom::query()->findOrFail($response->json('data.id'));
    $audit = AuditEvent::query()->where('action', 'classroom.created')->where('subject_id', $classroom->id)->sole();

    expect($classroom->staffRoleOf($user))->toBe(ClassroomStaffRole::Teacher)
        ->and($audit->metadata)->toMatchArray(['host_workspace_id' => $this->host->id, 'asks_student_number' => true])
        ->and(json_encode($audit->metadata))->not->toContain('Basis Data B');
})->with(['owner', 'member']);

test('a viewer of the host or a stranger cannot create a class', function (?string $role): void {
    $user = User::factory()->create();

    if ($role !== null) {
        addWorkspaceMember($this->host, $user, WorkspaceRole::from($role));
    }

    $this->actingAs($user, 'web')
        ->postJson("/api/v1/app/workspaces/{$this->host->id}/classrooms", ['name' => 'X', 'ends_at' => now()->addMonth()->toAtomString()])
        ->assertForbidden()
        ->assertJsonMissingPath('code');
})->with(['viewer' => 'viewer', 'stranger' => null]);

test('a host at its class limit, a team without a host profile, and a personal workspace are refused', function (): void {
    learnClassroom($this->teacher, $this->host, ['name' => 'Kelas kedua']);
    $body = ['name' => 'Kelas ketiga', 'ends_at' => now()->addMonth()->toAtomString()];

    $this->actingAs($this->teacher, 'web')
        ->postJson("/api/v1/app/workspaces/{$this->host->id}/classrooms", $body)
        ->assertUnprocessable()
        ->assertJson(['code' => 'CLASSROOM_LIMIT_REACHED', 'limit' => 2, 'current' => 2]);

    $team = teamWorkspace($this->teacher);
    $this->postJson("/api/v1/app/workspaces/{$team->id}/classrooms", $body)
        ->assertUnprocessable()
        ->assertJson(['code' => 'CLASSROOM_LIMIT_REACHED', 'limit' => 0, 'current' => 0]);

    $personal = $this->teacher->personalWorkspace()->firstOrFail();
    $personal->update(['limit_profile_id' => $this->host->limit_profile_id]);
    $this->postJson("/api/v1/app/workspaces/{$personal->id}/classrooms", $body)
        ->assertUnprocessable()
        ->assertJson(['code' => 'CLASSROOM_LIMIT_REACHED', 'limit' => 0]);
});

test('the installation default opens classes on teams without a profile', function (): void {
    config(['sakala.learn.default_max_classrooms' => '1']);
    $team = teamWorkspace($this->teacher);

    $this->actingAs($this->teacher, 'web')
        ->postJson("/api/v1/app/workspaces/{$team->id}/classrooms", ['name' => 'Kelas', 'ends_at' => now()->addMonth()->toAtomString()])
        ->assertCreated()
        ->assertJsonPath('data.max_participants', 10);
});

test('class settings are validated', function (array $body, string $field): void {
    $this->actingAs($this->teacher, 'web')
        ->postJson("/api/v1/app/workspaces/{$this->host->id}/classrooms", [
            'name' => 'Kelas',
            'ends_at' => now()->addMonth()->toAtomString(),
            ...$body,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'ends in the past' => [['ends_at' => '2020-01-01T00:00:00+07:00'], 'ends_at'],
    'runs more than a year' => [['ends_at' => '2030-01-01T00:00:00+07:00'], 'ends_at'],
    'archive too short' => [['archive_days' => 6], 'archive_days'],
    'archive too long' => [['archive_days' => 91], 'archive_days'],
    'name too long' => [['name' => str_repeat('a', 121)], 'name'],
]);

test('host members list classes; only staff see their role and the link state', function (): void {
    $member = User::factory()->create();
    addWorkspaceMember($this->host, $member, WorkspaceRole::Member);

    $this->actingAs($this->teacher, 'web')
        ->getJson("/api/v1/app/workspaces/{$this->host->id}/classrooms")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.role', 'teacher')
        ->assertJsonPath('data.0.join_link_expires_at', now()->addDays(14)->toAtomString());

    $this->actingAs($member, 'web')
        ->getJson("/api/v1/app/workspaces/{$this->host->id}/classrooms")
        ->assertOk()
        ->assertJsonPath('data.0.role', null)
        ->assertJsonPath('data.0.join_link_expires_at', null)
        ->assertJsonMissingPath('data.0.token');

    $this->actingAs(User::factory()->create(), 'web')
        ->getJson("/api/v1/app/workspaces/{$this->host->id}/classrooms")
        ->assertForbidden();
});

test('only staff read a class, and only its teachers change it', function (): void {
    $mentor = User::factory()->create();
    addWorkspaceMember($this->host, $mentor, WorkspaceRole::Viewer);
    addClassroomStaff($this->classroom, $mentor, ClassroomStaffRole::Mentor);
    $hostOwner = User::factory()->create();
    addWorkspaceMember($this->host, $hostOwner, WorkspaceRole::Owner);
    $url = "/api/v1/app/classrooms/{$this->classroom->id}";

    $this->actingAs($mentor, 'web')->getJson($url)->assertOk()->assertJsonPath('data.role', 'mentor');
    $this->actingAs($mentor, 'web')->patchJson($url, ['name' => 'Diubah mentor'])->assertForbidden();
    $this->actingAs($mentor, 'web')->postJson("{$url}/join-link")->assertForbidden();
    $this->actingAs($mentor, 'web')->deleteJson("{$url}/join-link")->assertForbidden();

    // Owning the host is not enough to see a class's participants.
    $this->actingAs($hostOwner, 'web')->getJson($url)->assertForbidden();
    $this->actingAs($hostOwner, 'web')->patchJson($url, ['name' => 'X'])->assertForbidden();

    $this->actingAs($this->teacher, 'web')
        ->patchJson($url, ['name' => 'Pemrograman Web B', 'archive_days' => 14, 'asks_student_number' => true])
        ->assertOk()
        ->assertJsonPath('data.name', 'Pemrograman Web B')
        ->assertJsonPath('data.archive_days', 14)
        ->assertJsonPath('data.asks_student_number', true);

    $audit = AuditEvent::query()->where('action', 'classroom.updated')->sole();
    expect($audit->metadata['fields'])->toEqualCanonicalizing(['name', 'archive_days', 'asks_student_number'])
        ->and(json_encode($audit->metadata))->not->toContain('Pemrograman Web B');
});

test('staff of one class are refused on another class of the same host', function (): void {
    $other = User::factory()->create();
    addWorkspaceMember($this->host, $other, WorkspaceRole::Member);
    $otherClass = learnClassroom($other, $this->host, ['name' => 'Kelas B']);

    $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/classrooms/{$otherClass->id}")->assertForbidden();
    $this->actingAs($this->teacher, 'web')->postJson("/api/v1/app/classrooms/{$otherClass->id}/join-link")->assertForbidden();
    $this->actingAs($other, 'web')->getJson("/api/v1/app/classrooms/{$this->classroom->id}")->assertForbidden();
});

test('a teacher who leaves the host loses the class', function (): void {
    $teacher = User::factory()->create();
    $membership = addWorkspaceMember($this->host, $teacher, WorkspaceRole::Member);
    addClassroomStaff($this->classroom, $teacher, ClassroomStaffRole::Teacher);
    $membership->delete();

    $this->actingAs($teacher, 'web')->getJson("/api/v1/app/classrooms/{$this->classroom->id}")->assertForbidden();
});

test('a class link is stored as a hash and encrypted, read again by its teacher, and replacing it kills the old one', function (): void {
    $response = $this->actingAs($this->teacher, 'web')
        ->postJson("/api/v1/app/classrooms/{$this->classroom->id}/join-link")
        ->assertCreated()
        ->assertJsonPath('data.classroom_id', $this->classroom->id)
        ->assertJsonPath('data.expires_at', now()->addDays(14)->toAtomString());

    $token = $response->json('data.token');
    $row = Classroom::query()->findOrFail($this->classroom->id);

    $stored = DB::table('classrooms')->where('id', $this->classroom->id)->value('join_token_encrypted');

    expect($token)->toMatch('/^[A-Za-z0-9_-]{43}$/')
        ->and($row->join_token_hash)->toBe(hash('sha256', $token))
        ->and($stored)->not->toBeNull()->not->toContain($token)
        ->and(Crypt::decryptString($stored))->toBe($token)
        ->and($row->toArray())->not->toHaveKeys(['join_token_hash', 'join_token_encrypted'])
        ->and(json_encode(AuditEvent::query()->pluck('metadata')))->not->toContain($token);

    // The teacher copies it again later.
    $this->getJson("/api/v1/app/classrooms/{$this->classroom->id}/join-link")
        ->assertOk()
        ->assertExactJson(['data' => ['classroom_id' => $this->classroom->id, 'token' => $token, 'expires_at' => now()->addDays(14)->toAtomString()]]);

    $this->getJson("/api/v1/public/classroom-invites/{$this->token}")
        ->assertNotFound()
        ->assertJsonPath('code', 'CLASSROOM_INVITE_INVALID');
    $this->getJson("/api/v1/public/classroom-invites/{$token}")->assertOk();

    $replaced = AuditEvent::query()->where('action', 'classroom.join_link_created')->latest('id')->firstOrFail();
    expect($replaced->metadata['replaced'])->toBeTrue();
});

test('a wrong, revoked, or expired link gets one answer', function (string $case): void {
    $participant = User::factory()->create();
    $token = $this->token;

    match ($case) {
        'wrong' => $token = str_repeat('x', 43),
        'revoked' => $this->actingAs($this->teacher, 'web')->deleteJson("/api/v1/app/classrooms/{$this->classroom->id}/join-link")->assertNoContent(),
        'expired' => $this->travel(14)->days(),
        'too long' => $token = str_repeat('a', 128),
    };

    $show = $this->getJson("/api/v1/public/classroom-invites/{$token}");
    $join = joinClassroom($this, $participant, $token);

    foreach ([$show, $join] as $response) {
        $response->assertNotFound()->assertExactJson([
            'message' => 'Tautan kelas ini tidak berlaku. Minta tautan baru ke pengajarmu.',
            'code' => 'CLASSROOM_INVITE_INVALID',
        ]);
    }

    expect(ClassroomEnrollment::query()->count())->toBe(0);
})->with(['wrong', 'revoked', 'expired', 'too long']);

test('revoking a class link twice is fine', function (): void {
    $url = "/api/v1/app/classrooms/{$this->classroom->id}/join-link";
    $this->actingAs($this->teacher, 'web')->deleteJson($url)->assertNoContent();
    $this->actingAs($this->teacher, 'web')->deleteJson($url)->assertNoContent();

    expect(AuditEvent::query()->where('action', 'classroom.join_link_revoked')->count())->toBe(1);

    // Nothing left to copy, for teachers only.
    $this->actingAs($this->teacher, 'web')->getJson($url)->assertNotFound()->assertJsonPath('code', 'CLASSROOM_JOIN_LINK_MISSING');
});

test('only teachers read the class link again', function (): void {
    $mentor = User::factory()->create();
    addWorkspaceMember($this->host, $mentor, WorkspaceRole::Member);
    addClassroomStaff($this->classroom, $mentor, ClassroomStaffRole::Mentor);
    $url = "/api/v1/app/classrooms/{$this->classroom->id}/join-link";

    $this->actingAs($mentor, 'web')->getJson($url)->assertForbidden();
    $this->actingAs(User::factory()->create(), 'web')->getJson($url)->assertForbidden();
    $this->actingAs($this->teacher, 'web')->getJson($url)->assertOk()->assertJsonPath('data.token', $this->token);

    $this->travel(14)->days();
    $this->actingAs($this->teacher, 'web')->getJson($url)->assertNotFound()->assertJsonPath('code', 'CLASSROOM_JOIN_LINK_MISSING');
});

test('anyone reads a link without a session: names, the student number question, and the expiry only', function (): void {
    $this->getJson("/api/v1/public/classroom-invites/{$this->token}")
        ->assertOk()
        ->assertExactJson(['data' => [
            'classroom_name' => 'Pemrograman Web A',
            'host_name' => $this->host->name,
            'teacher_names' => ['Bu Rani'],
            'asks_student_number' => false,
            'kind' => 'link',
            'expires_at' => now()->addDays(14)->toAtomString(),
            'student_number_provided' => null,
        ]]);

    expect(ClassroomEnrollment::query()->count())->toBe(0)
        ->and(Workspace::query()->where('type', WorkspaceType::ClassSeat)->count())->toBe(0);
});

test('reading the link of a class past its end date answers archived', function (): void {
    // The link still has days left when the class ends.
    $this->classroom->update(['ends_at' => now()->addDays(3)]);
    $this->travel(3)->days();
    $this->travel(1)->minutes();

    $this->getJson("/api/v1/public/classroom-invites/{$this->token}")
        ->assertConflict()
        ->assertJsonPath('code', 'CLASSROOM_ARCHIVED');
});

test('joining makes a class seat the participant owns, with the staff as viewers under the seat profile', function (): void {
    $mentor = User::factory()->create();
    addWorkspaceMember($this->host, $mentor, WorkspaceRole::Viewer);
    addClassroomStaff($this->classroom, $mentor, ClassroomStaffRole::Mentor);
    $participant = User::factory()->create(['name' => 'Andi']);

    $response = joinClassroom($this, $participant, $this->token)->assertCreated();

    $seat = seatOf($participant);
    $hostProfile = LimitProfile::query()->findOrFail($this->host->limit_profile_id);

    $response->assertJsonPath('data.classroom_id', $this->classroom->id)
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.source', 'link')
        ->assertJsonPath('data.student_number', null)
        ->assertJsonPath('data.seat_workspace.id', $seat->id)
        ->assertJsonPath('data.seat_workspace.type', 'class_seat')
        ->assertJsonPath('data.seat_workspace.name', 'Pemrograman Web A · Kursi 1');

    expect($seat->type)->toBe(WorkspaceType::ClassSeat)
        ->and($seat->limit_profile_id)->toBe($hostProfile->classroom_seat_limit_profile_id)
        ->and($seat->limit_profile_source)->toBe(LimitProfileSource::Classroom)
        ->and($seat->roleOf($participant))->toBe(WorkspaceRole::Owner)
        ->and($seat->roleOf($this->teacher))->toBe(WorkspaceRole::Viewer)
        ->and($seat->roleOf($mentor))->toBe(WorkspaceRole::Viewer)
        ->and($seat->members()->count())->toBe(3);

    $workspaces = $this->actingAs($participant, 'web')->getJson('/api/v1/app/workspaces')->assertOk();
    expect(collect($workspaces->json('data'))->firstWhere('id', $seat->id))
        ->toMatchArray(['type' => 'class_seat', 'role' => 'owner']);

    $this->actingAs($this->teacher, 'web')
        ->getJson("/api/v1/app/classrooms/{$this->classroom->id}")
        ->assertJsonPath('data.participants_count', 1);

    $joined = AuditEvent::query()->where('action', 'classroom.joined')->sole();
    expect($joined->metadata)->toMatchArray(['enrollment_id' => $response->json('data.id'), 'seat_workspace_id' => $seat->id, 'source' => 'link'])
        ->and($joined->actor_id)->toBe((string) $participant->id);
});

test('a class that asks for a student number requires one, keeps it, and never audits it', function (): void {
    $this->classroom->update(['asks_student_number' => true]);
    $participant = User::factory()->create();

    joinClassroom($this, $participant, $this->token)->assertUnprocessable()->assertJsonValidationErrors('student_number');
    joinClassroom($this, $participant, $this->token, ['student_number' => 'A 1/2'])->assertUnprocessable()->assertJsonValidationErrors('student_number');
    joinClassroom($this, $participant, $this->token, ['student_number' => str_repeat('1', 33)])->assertUnprocessable()->assertJsonValidationErrors('student_number');

    joinClassroom($this, $participant, $this->token, ['student_number' => '2311-102.07'])
        ->assertCreated()
        ->assertJsonPath('data.student_number', '2311-102.07');

    expect(json_encode(AuditEvent::query()->pluck('metadata')))->not->toContain('2311-102.07');
});

test('a class that does not ask for a student number drops one sent anyway', function (): void {
    joinClassroom($this, User::factory()->create(), $this->token, ['student_number' => '2311102'])
        ->assertCreated()
        ->assertJsonPath('data.student_number', null);
});

test('joining needs a verified account email, checked before the token', function (): void {
    $unverified = User::factory()->unverified()->create();

    foreach ([$this->token, str_repeat('x', 43)] as $token) {
        joinClassroom($this, $unverified, $token)
            ->assertForbidden()
            ->assertJsonPath('code', 'EMAIL_VERIFICATION_REQUIRED');
    }

    expect(ClassroomEnrollment::query()->count())->toBe(0);
});

test('joining twice answers already joined with the seat to open', function (): void {
    $participant = User::factory()->create();
    joinClassroom($this, $participant, $this->token)->assertCreated();

    joinClassroom($this, $participant, $this->token)
        ->assertConflict()
        ->assertJson(['code' => 'CLASSROOM_ALREADY_JOINED', 'seat_workspace_id' => seatOf($participant)->id]);

    expect(ClassroomEnrollment::query()->count())->toBe(1);
});

test('a full class refuses the next participant', function (): void {
    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update(['max_classroom_participants' => 1]);
    joinClassroom($this, User::factory()->create(), $this->token)->assertCreated();
    $late = User::factory()->create();

    joinClassroom($this, $late, $this->token)
        ->assertUnprocessable()
        ->assertJson(['code' => 'CLASSROOM_FULL', 'limit' => 1, 'message' => 'Kelas ini sudah penuh. Hubungi pengajarmu.']);

    expect(Workspace::query()->where('type', WorkspaceType::ClassSeat)->count())->toBe(1);
});

test('a class past its end date takes no one and makes no link', function (): void {
    $this->travelTo($this->classroom->ends_at->subDay());
    $token = learnJoinToken($this->teacher, $this->classroom);
    $this->travelTo($this->classroom->ends_at->addMinute());

    joinClassroom($this, User::factory()->create(), $token)
        ->assertConflict()
        ->assertJsonPath('code', 'CLASSROOM_ARCHIVED');

    $this->actingAs($this->teacher, 'web')
        ->postJson("/api/v1/app/classrooms/{$this->classroom->id}/join-link")
        ->assertConflict()
        ->assertJsonPath('code', 'CLASSROOM_ARCHIVED');
});

test('a seat profile deleted from the host leaves new seats on the class seat defaults', function (): void {
    $hostProfile = LimitProfile::query()->findOrFail($this->host->limit_profile_id);
    LimitProfile::query()->whereKey($hostProfile->classroom_seat_limit_profile_id)->delete();
    $participant = User::factory()->create();

    joinClassroom($this, $participant, $this->token)->assertCreated();

    expect(seatOf($participant)->limit_profile_id)->toBeNull()
        ->and(seatOf($participant)->limit_profile_source)->toBeNull();
});

test('a seat does not count towards the teams a participant may own', function (): void {
    config(['sakala.workspaces.max_owned_teams_per_user' => 1]);
    $participant = User::factory()->create();
    joinClassroom($this, $participant, $this->token)->assertCreated();

    $this->actingAs($participant, 'web')
        ->postJson('/api/v1/app/workspaces', ['name' => 'Tim sendiri'])
        ->assertCreated();
});

test('participants cannot see each other, and staff read a seat without its secrets', function (): void {
    $andi = User::factory()->create();
    $budi = User::factory()->create();
    joinClassroom($this, $andi, $this->token)->assertCreated();
    joinClassroom($this, $budi, $this->token)->assertCreated();
    $andiSeat = seatOf($andi);
    $budiSeat = seatOf($budi);
    $project = Project::factory()->inWorkspace($budiSeat, $budi)->create();
    $secret = EnvironmentVariable::factory()->for($project)->create(['is_secret' => true, 'encrypted_value' => 'rahasia-budi']);
    $node = databaseNode();
    $database = databaseIn($budiSeat, $node);

    // Andi sees nothing of Budi's seat.
    $this->actingAs($andi, 'web')->getJson("/api/v1/app/projects/{$project->id}")->assertForbidden();
    $this->actingAs($andi, 'web')->getJson("/api/v1/app/workspaces/{$budiSeat->id}")->assertForbidden();
    $this->actingAs($andi, 'web')->getJson("/api/v1/app/projects/{$project->id}/environment-variables")->assertForbidden();
    expect(collect($this->actingAs($andi, 'web')->getJson('/api/v1/app/projects')->json('data'))->pluck('id'))->not->toContain($project->id)
        ->and(collect($this->actingAs($andi, 'web')->getJson('/api/v1/app/workspaces')->json('data'))->pluck('id'))
        ->toContain($andiSeat->id)->not->toContain($budiSeat->id);

    // The teacher reads the project, never the secret or the database credentials, and changes nothing.
    $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/projects/{$project->id}")->assertOk();
    $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/projects/{$project->id}/deployments")->assertOk();
    $variables = $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/projects/{$project->id}/environment-variables")->assertOk();
    expect($variables->getContent())->not->toContain('rahasia-budi');
    $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/projects/{$project->id}/environment-variables/{$secret->id}/value")->assertForbidden();
    $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/workspaces/{$budiSeat->id}/databases/{$database->id}/credentials")->assertForbidden();
    $this->actingAs($this->teacher, 'web')->patchJson("/api/v1/app/projects/{$project->id}", ['branch' => 'dev'])->assertForbidden();
    $this->actingAs($this->teacher, 'web')->postJson("/api/v1/app/projects/{$project->id}/deployments")->assertForbidden();

    // Budi, the owner, reads his own secret.
    $this->actingAs($budi, 'web')->getJson("/api/v1/app/projects/{$project->id}/environment-variables/{$secret->id}/value")
        ->assertOk()
        ->assertJsonPath('data.value', 'rahasia-budi');
});

test('a class seat refuses rename, delete, members, invitations, and leaving through the workspace endpoints', function (): void {
    $participant = User::factory()->create();
    joinClassroom($this, $participant, $this->token)->assertCreated();
    $seat = seatOf($participant);
    $teacherMembership = WorkspaceMember::query()->where('workspace_id', $seat->id)->where('user_id', $this->teacher->id)->sole();
    $ownMembership = WorkspaceMember::query()->where('workspace_id', $seat->id)->where('user_id', $participant->id)->sole();
    $base = "/api/v1/app/workspaces/{$seat->id}";

    foreach ([$participant, $this->teacher] as $user) {
        $this->actingAs($user, 'web');
        $this->patchJson($base, ['name' => 'Ganti'])->assertForbidden();
        $this->deleteJson($base)->assertForbidden();
        $this->postJson("{$base}/leave")->assertForbidden();
        $this->postJson("{$base}/invitations", ['email' => 'teman@example.com', 'role' => 'member'])->assertForbidden();
        $this->getJson("{$base}/invitations")->assertForbidden();
        $this->deleteJson("{$base}/members/{$teacherMembership->id}")->assertForbidden();
        $this->patchJson("{$base}/members/{$teacherMembership->id}", ['role' => 'owner'])->assertForbidden();
        $this->patchJson("{$base}/members/{$ownMembership->id}", ['role' => 'viewer'])->assertForbidden();
    }

    // Reading the seat and its members stays open to its members.
    $this->actingAs($this->teacher, 'web')->getJson($base)->assertOk()->assertJsonPath('data.role', 'viewer');
    $members = $this->actingAs($participant, 'web')->getJson("{$base}/members")->assertOk()->assertJsonCount(2, 'data');
    expect($members->getContent())->not->toContain($this->teacher->email);

    expect(Workspace::query()->whereKey($seat->id)->value('name'))->toBe($seat->name)
        ->and($seat->members()->count())->toBe(2);
});

test('the workspace actions refuse a class seat on their own, behind the policy', function (Closure $call): void {
    $participant = User::factory()->create();
    joinClassroom($this, $participant, $this->token)->assertCreated();
    $seat = seatOf($participant);
    $teacherMembership = WorkspaceMember::query()->where('workspace_id', $seat->id)->where('user_id', $this->teacher->id)->sole();

    expect(fn () => $call($participant, $seat, $teacherMembership))->toThrow(WorkspaceManagedByClassroomException::class);
    expect($seat->members()->count())->toBe(2)
        ->and(Workspace::query()->whereKey($seat->id)->exists())->toBeTrue();
})->with([
    'rename' => fn (User $user, Workspace $seat) => app(RenameWorkspaceAction::class)->handle($user, $seat, 'Ganti'),
    'delete' => fn (User $user, Workspace $seat) => app(DeleteTeamWorkspaceAction::class)->handle($user, $seat),
    'invite' => fn (User $user, Workspace $seat) => app(InviteToWorkspaceAction::class)->handle($user, $seat, 'teman@example.com', WorkspaceRole::Member),
    'remove a teacher' => fn (User $user, Workspace $seat, WorkspaceMember $member) => app(RemoveWorkspaceMemberAction::class)->handle($user, $seat, $member),
    'change a role' => fn (User $user, Workspace $seat, WorkspaceMember $member) => app(ChangeWorkspaceMemberRoleAction::class)->handle($user, $seat, $member, WorkspaceRole::Owner),
]);

test('the managed-by-classroom refusal carries its code', function (): void {
    $response = (new WorkspaceManagedByClassroomException)->render(request());

    expect($response->getStatusCode())->toBe(409)
        ->and($response->getData(true)['code'])->toBe('WORKSPACE_MANAGED_BY_CLASSROOM');
});

test('a host with classes cannot be deleted, and its sole owner cannot delete the account', function (): void {
    $this->actingAs($this->teacher, 'web')
        ->deleteJson("/api/v1/app/workspaces/{$this->host->id}")
        ->assertConflict()
        ->assertJson(['code' => 'WORKSPACE_NOT_EMPTY', 'classrooms' => 1, 'projects' => 0]);

    expect(fn () => app(DeleteAccountAction::class)->handle($this->teacher))->toThrow(LastWorkspaceOwnerException::class);
});

test('regression: a teacher deletes a class without participants, and then the team and the account can go', function (): void {
    $this->actingAs($this->teacher, 'web')->deleteJson("/api/v1/app/classrooms/{$this->classroom->id}")->assertNoContent();

    expect(Classroom::query()->whereKey($this->classroom->id)->exists())->toBeFalse()
        ->and(AuditEvent::query()->where('action', 'classroom.deleted')->where('subject_id', $this->classroom->id)->exists())->toBeTrue();

    $this->actingAs($this->teacher, 'web')->deleteJson("/api/v1/app/workspaces/{$this->host->id}")->assertNoContent();
    app(DeleteAccountAction::class)->handle($this->teacher);

    expect(User::query()->whereKey($this->teacher->id)->exists())->toBeFalse();
});

test('regression: deleting the host owner account works once its classes are gone', function (): void {
    $this->actingAs($this->teacher, 'web')->deleteJson("/api/v1/app/classrooms/{$this->classroom->id}")->assertNoContent();

    app(DeleteAccountAction::class)->handle($this->teacher);

    expect(Workspace::query()->whereKey($this->host->id)->exists())->toBeFalse();
});

test('a class with active participants is not deleted, and mentors cannot delete one', function (): void {
    joinClassroom($this, User::factory()->create(), $this->token)->assertCreated();
    $mentor = User::factory()->create();
    addWorkspaceMember($this->host, $mentor, WorkspaceRole::Member);
    addClassroomStaff($this->classroom, $mentor, ClassroomStaffRole::Mentor);

    $this->actingAs($mentor, 'web')->deleteJson("/api/v1/app/classrooms/{$this->classroom->id}")->assertForbidden();
    $this->actingAs($this->teacher, 'web')
        ->deleteJson("/api/v1/app/classrooms/{$this->classroom->id}")
        ->assertConflict()
        ->assertJson(['code' => 'CLASSROOM_NOT_EMPTY', 'participants' => 1]);

    expect(Classroom::query()->whereKey($this->classroom->id)->exists())->toBeTrue();
});

test('joining is rate limited per account, and reading a link per IP', function (): void {
    config(['sakala.rate_limits.classroom_join' => 3, 'sakala.rate_limits.classroom_invite' => 3]);
    $user = User::factory()->create();
    RateLimiter::clear('classroom-join:'.$user->id);
    RateLimiter::clear('classroom-invite:127.0.0.1');

    for ($i = 0; $i < 3; $i++) {
        joinClassroom($this, $user, str_repeat('y', 43))->assertNotFound();
        $this->getJson('/api/v1/public/classroom-invites/'.str_repeat('y', 43))->assertNotFound();
    }

    joinClassroom($this, $user, $this->token)->assertTooManyRequests();
    $this->getJson("/api/v1/public/classroom-invites/{$this->token}")->assertTooManyRequests();
});

test('an admin sets the host fields on a limit profile; a profile cannot be its own seat profile', function (): void {
    $admin = adminApiAdmin();
    $seat = LimitProfile::factory()->create();

    $created = $this->actingAs($admin, 'web')->postJson('/api/v1/admin/limit-profiles', [
        'reason' => 'pilot kelas',
        'name' => 'Host kelas pilot',
        'max_projects' => 2,
        'max_active_containers' => 2,
        'max_active_deployments' => 1,
        'max_memory_mb' => 512,
        'max_cpu_millis' => 1000,
        'max_classrooms' => 1,
        'max_classroom_participants' => 10,
        'classroom_seat_limit_profile_id' => $seat->id,
        'max_classroom_active_containers' => 3,
        'max_classroom_builds_per_hour' => 20,
    ])->assertCreated()
        ->assertJsonPath('data.max_classrooms', 1)
        ->assertJsonPath('data.max_classroom_participants', 10)
        ->assertJsonPath('data.classroom_seat_limit_profile_id', $seat->id)
        ->assertJsonPath('data.max_classroom_active_containers', 3)
        ->assertJsonPath('data.max_classroom_builds_per_hour', 20);

    $id = $created->json('data.id');

    $this->patchJson("/api/v1/admin/limit-profiles/{$id}", ['reason' => 'salah', 'classroom_seat_limit_profile_id' => $id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('classroom_seat_limit_profile_id');
    $this->patchJson("/api/v1/admin/limit-profiles/{$id}", ['reason' => 'salah', 'max_classrooms' => -1])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('max_classrooms');
});

test('the OpenAPI document describes the Learn endpoints, their codes, and their types', function (): void {
    config()->set('scramble.enabled', true);
    $document = $this->getJson('/docs/api.json')->assertOk()->json();
    $paths = $document['paths'];
    $schemas = $document['components']['schemas'];
    $codesOf = function (array $response) use ($document): array {
        if (isset($response['$ref'])) {
            $response = $document['components']['responses'][basename($response['$ref'])];
        }

        $schema = $response['content']['application/json']['schema'] ?? [];

        return collect($schema['anyOf'] ?? [$schema])->flatMap(fn (array $variant): array => $variant['properties']['code']['enum'] ?? [])->all();
    };

    $accept = $paths['/v1/app/classroom-invites/{token}/accept']['post']['responses'];
    $show = $paths['/v1/public/classroom-invites/{token}']['get']['responses'];
    $create = $paths['/v1/app/workspaces/{workspace}/classrooms']['post']['responses'];
    $link = $paths['/v1/app/classrooms/{classroom}/join-link'];

    expect($paths)->toHaveKeys(['/v1/app/workspaces/{workspace}/classrooms', '/v1/app/classrooms/{classroom}'])
        ->and($codesOf($accept[403]))->toContain('EMAIL_VERIFICATION_REQUIRED')
        ->and($codesOf($accept[404]))->toContain('CLASSROOM_INVITE_INVALID')
        ->and($codesOf($accept[409]))->toContain('CLASSROOM_ARCHIVED', 'CLASSROOM_ALREADY_JOINED')
        ->and($codesOf($accept[422]))->toContain('CLASSROOM_FULL')
        ->and($codesOf($show[404]))->toContain('CLASSROOM_INVITE_INVALID')
        ->and($codesOf($show[409]))->toContain('CLASSROOM_ARCHIVED')
        ->and($codesOf($link['get']['responses'][404]))->toContain('CLASSROOM_JOIN_LINK_MISSING')
        ->and($codesOf($paths['/v1/app/classrooms/{classroom}']['delete']['responses'][409]))->toContain('CLASSROOM_NOT_EMPTY', 'CLASSROOM_REMOVED_SEATS_PENDING')
        ->and($codesOf($create[422]))->toContain('CLASSROOM_LIMIT_REACHED')
        ->and($codesOf($link['post']['responses'][409]))->toContain('CLASSROOM_ARCHIVED')
        ->and($link['delete']['responses'])->toHaveKey(204);

    $classroom = $schemas['ClassroomResource']['properties'];
    $invite = $schemas['ClassroomInviteResource']['properties'];

    expect($classroom['participants_count']['type'])->toBe('integer')
        ->and($classroom['max_participants']['type'])->toBe('integer')
        ->and($classroom['asks_student_number']['type'])->toBe('boolean')
        ->and($classroom['role']['enum'])->toContain('teacher', 'mentor')
        ->and($classroom['join_link_expires_at']['type'])->toBe(['string', 'null'])
        ->and($schemas['ClassroomJoinLinkResource']['properties']['token']['type'])->toBe('string')
        ->and($invite['teacher_names']['type'])->toBe('array')
        ->and($invite['teacher_names']['items']['type'])->toBe('string')
        ->and($invite['asks_student_number']['type'])->toBe('boolean')
        ->and($invite['expires_at']['type'])->toBe('string')
        ->and($invite['student_number_provided']['type'])->toBe(['boolean', 'null'])
        ->and($invite)->not->toHaveKey('student_number')
        ->and($classroom['expired_invitations_count']['type'])->toBe('integer')
        ->and($invite)->not->toHaveKeys(['seat_workspace_id', 'can_join', 'classroom_id'])
        ->and($schemas['ClassroomEnrollmentResource']['properties']['seat_workspace']['type'])->toContain('object')
        ->and($schemas['PilotLimitsResource']['properties']['learn']['properties']['max_classrooms']['type'])->toBe('integer')
        ->and($schemas['PilotLimitsResource']['properties']['learn']['properties']['enabled']['type'])->toBe('boolean')
        ->and($schemas['LimitProfileResource']['properties']['max_classrooms']['type'])->toBe(['integer', 'null']);
});

test('enrollments of one account stay unique per class in the database', function (): void {
    $participant = User::factory()->create();
    joinClassroom($this, $participant, $this->token)->assertCreated();

    expect(fn () => ClassroomEnrollment::query()->create([
        'classroom_id' => $this->classroom->id,
        'user_id' => $participant->id,
        'status' => ClassroomEnrollmentStatus::Active,
        'source' => 'link',
    ]))->toThrow(UniqueConstraintViolationException::class);
});
