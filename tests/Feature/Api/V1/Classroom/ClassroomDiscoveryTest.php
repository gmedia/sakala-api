<?php

declare(strict_types=1);

use App\Enums\ClassroomStaffRole;
use App\Enums\ClassroomStatus;
use App\Enums\WorkspaceRole;
use App\Models\ClassroomEnrollment;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// A participant finds their class from their class seat, in any browser
// (contract gap from Console #192, 1 December 2026): WorkspaceResource
// carries `classroom` for a class seat, and CLASSROOM_ALREADY_JOINED names
// the class.

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.learn.enabled' => true]);
    Notification::fake();

    $this->teacher = User::factory()->create();
    $this->host = learnHost($this->teacher, ['max_classrooms' => 5, 'max_classroom_participants' => 20]);
    $this->classroom = learnClassroom($this->teacher, $this->host);
    $this->token = learnJoinToken($this->teacher, $this->classroom);
    $this->mentor = User::factory()->create();
    addWorkspaceMember($this->host, $this->mentor, WorkspaceRole::Viewer);
    addClassroomStaff($this->classroom, $this->mentor, ClassroomStaffRole::Mentor);

    $this->participant = User::factory()->create();
    $this->seat = learnJoin($this->participant, $this->token);
});

/** @return array<string, mixed> */
function workspaceRow(object $test, User $user, string $workspaceId): array
{
    $rows = collect($test->actingAs($user, 'web')->getJson('/api/v1/app/workspaces')->assertOk()->json('data'));

    /** @var array<string, mixed> */
    return $rows->firstWhere('id', $workspaceId) ?? [];
}

test('a class seat names its class to its participant, in the list and alone', function (): void {
    $expected = [
        'id' => $this->classroom->id,
        'name' => 'Pemrograman Web A',
        'status' => 'active',
        'ends_at' => $this->classroom->ends_at->toAtomString(),
        'purge_at' => null,
        'seat_status' => 'active',
        'seat_deletes_at' => null,
    ];

    expect(workspaceRow($this, $this->participant, $this->seat->id))
        ->toMatchArray(['type' => 'class_seat', 'role' => 'owner', 'classroom' => $expected]);

    $this->actingAs($this->participant, 'web')->getJson("/api/v1/app/workspaces/{$this->seat->id}")
        ->assertOk()
        ->assertJsonPath('data.classroom', $expected);
});

test('the class staff see the class on the seats they view', function (): void {
    foreach ([$this->teacher, $this->mentor] as $staff) {
        expect(workspaceRow($this, $staff, $this->seat->id))
            ->toMatchArray(['role' => 'viewer'])
            ->and(workspaceRow($this, $staff, $this->seat->id)['classroom']['id'])->toBe($this->classroom->id);

        $this->actingAs($staff, 'web')->getJson("/api/v1/app/workspaces/{$this->seat->id}")
            ->assertOk()
            ->assertJsonPath('data.classroom.id', $this->classroom->id);
    }
});

test('every other workspace type has classroom null, always present', function (): void {
    $team = teamWorkspace($this->participant);
    $rows = collect($this->actingAs($this->participant, 'web')->getJson('/api/v1/app/workspaces')->assertOk()->json('data'));

    foreach ($rows->whereIn('type', ['personal', 'team']) as $row) {
        expect($row)->toHaveKey('classroom')
            ->and($row['classroom'])->toBeNull();
    }

    expect($rows->pluck('type')->sort()->values()->all())->toBe(['class_seat', 'personal', 'team']);

    // The host is a team: its classes are not on it.
    $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/workspaces/{$this->host->id}")
        ->assertOk()
        ->assertJsonPath('data.classroom', null);
    $this->actingAs($this->participant, 'web')->getJson("/api/v1/app/workspaces/{$team->id}")
        ->assertOk()
        ->assertJsonPath('data.classroom', null);
});

test('another participant, staff of another class, and a non-staff host owner never receive the seat or its class', function (): void {
    $other = User::factory()->create();
    $otherSeat = learnJoin($other, $this->token);

    $otherTeacher = User::factory()->create();
    addWorkspaceMember($this->host, $otherTeacher, WorkspaceRole::Member);
    $classB = learnClassroom($otherTeacher, $this->host, ['name' => 'Kelas B']);
    $seatB = learnJoin(User::factory()->create(), learnJoinToken($otherTeacher, $classB));

    $hostOwner = User::factory()->create();
    addWorkspaceMember($this->host, $hostOwner, WorkspaceRole::Owner);

    foreach ([$other, $otherTeacher, $hostOwner] as $user) {
        $this->actingAs($user, 'web')->getJson("/api/v1/app/workspaces/{$this->seat->id}")->assertForbidden();
        expect(workspaceRow($this, $user, $this->seat->id))->toBe([]);
    }

    // Each sees only the class of a seat they belong to.
    expect(workspaceRow($this, $other, $otherSeat->id)['classroom']['id'])->toBe($this->classroom->id)
        ->and(workspaceRow($this, $otherTeacher, $seatB->id)['classroom']['id'])->toBe($classB->id);
    $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/workspaces/{$seatB->id}")->assertForbidden();
});

test('listing workspaces costs the same number of queries for 1 or 4 class seats, and none more without one', function (): void {
    $queriesOf = function (User $user): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($user, 'web')->getJson('/api/v1/app/workspaces')->assertOk();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return $queries;
    };

    // The teacher views one seat; the participant owns one.
    $teacherOne = count($queriesOf($this->teacher));
    $participantOne = count($queriesOf($this->participant));

    foreach (range(1, 3) as $n) {
        learnJoin(User::factory()->create(), $this->token);
        $classroom = learnClassroom($this->teacher, $this->host, ['name' => "Kelas {$n}"]);
        learnJoin($this->participant, learnJoinToken($this->teacher, $classroom));
    }

    expect(Workspace::query()->whereHas('members', fn ($members) => $members->where('user_id', $this->participant->id))->where('type', 'class_seat')->count())->toBe(4)
        ->and(count($queriesOf($this->teacher)))->toBe($teacherOne)
        ->and(count($queriesOf($this->participant)))->toBe($participantOne);

    // The classes of all seats come in one query; an account without a class
    // seat never reads the class tables for this list.
    $classQueries = fn (array $queries): int => collect($queries)->filter(fn (string $sql): bool => str_contains($sql, 'classroom'))->count();
    $plain = User::factory()->create();
    teamWorkspace($plain);

    expect($classQueries($queriesOf($this->participant)))->toBe(1)
        ->and($classQueries($queriesOf($this->teacher)))->toBe(1)
        ->and($classQueries($queriesOf($plain)))->toBe(0);
});

test('an archived class still shows on its seat with its status', function (): void {
    $this->classroom->update(['status' => ClassroomStatus::Archived]);

    $this->actingAs($this->participant, 'web')->getJson("/api/v1/app/workspaces/{$this->seat->id}")
        ->assertOk()
        ->assertJsonPath('data.classroom.status', 'archived');
});

test('CLASSROOM_ALREADY_JOINED names the class and the seat', function (): void {
    $this->actingAs($this->participant, 'web')->postJson("/api/v1/app/classroom-invites/{$this->token}/accept")
        ->assertConflict()
        ->assertExactJson([
            'message' => 'Kamu sudah bergabung di kelas ini.',
            'code' => 'CLASSROOM_ALREADY_JOINED',
            'classroom_id' => $this->classroom->id,
            'seat_workspace_id' => $this->seat->id,
        ]);
});

test('accepting still answers classroom_id and the seat, and that seat names the class', function (): void {
    $student = User::factory()->create();

    $enrollment = $this->actingAs($student, 'web')->postJson("/api/v1/app/classroom-invites/{$this->token}/accept")
        ->assertCreated()
        ->assertJsonPath('data.classroom_id', $this->classroom->id)
        ->json('data');

    $this->actingAs($student, 'web')->getJson("/api/v1/app/workspaces/{$enrollment['seat_workspace']['id']}")
        ->assertOk()
        ->assertJsonPath('data.classroom.id', $this->classroom->id);
    expect(ClassroomEnrollment::query()->whereKey($enrollment['id'])->value('seat_workspace_id'))->toBe($enrollment['seat_workspace']['id']);
});

test('the OpenAPI document gives WorkspaceResource.classroom and CLASSROOM_ALREADY_JOINED.classroom_id', function (): void {
    config()->set('scramble.enabled', true);
    $document = $this->getJson('/docs/api.json')->assertOk()->json();
    $workspace = $document['components']['schemas']['WorkspaceResource'];
    $classroom = $workspace['properties']['classroom'];

    expect($workspace['required'])->toContain('classroom')
        ->and($classroom['type'])->toBe(['object', 'null'])
        ->and(array_keys($classroom['properties']))->toBe(['id', 'name', 'status', 'ends_at', 'purge_at', 'seat_status', 'seat_deletes_at'])
        ->and($classroom['properties']['status']['$ref'])->toBe('#/components/schemas/ClassroomStatus')
        ->and($classroom['properties']['seat_status']['$ref'])->toBe('#/components/schemas/ClassroomEnrollmentStatus')
        ->and($classroom['required'])->toBe(['id', 'name', 'status', 'ends_at', 'purge_at', 'seat_status', 'seat_deletes_at']);

    $conflict = $document['paths']['/v1/app/classroom-invites/{token}/accept']['post']['responses'][409]['content']['application/json']['schema']['anyOf'];
    $joined = collect($conflict)->first(fn (array $variant): bool => ($variant['properties']['code']['enum'] ?? []) === ['CLASSROOM_ALREADY_JOINED']);
    expect($joined['required'])->toBe(['message', 'code', 'classroom_id', 'seat_workspace_id'])
        ->and($joined['properties']['classroom_id']['type'])->toBe('string');
});
