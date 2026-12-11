<?php

declare(strict_types=1);

use App\Actions\Assignment\TakeAssignmentSnapshotsAction;
use App\Enums\AssignmentCheckResult;
use App\Enums\AssignmentCheckTrigger;
use App\Enums\AssignmentParticipantStatus;
use App\Enums\ClassroomStaffRole;
use App\Enums\ClassroomStatus;
use App\Enums\DeploymentStatus;
use App\Enums\WorkspaceRole;
use App\Models\Assignment;
use App\Models\AssignmentCheck;
use App\Models\AssignmentSnapshot;
use App\Models\AssignmentSubmission;
use App\Models\ClassroomEnrollment;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

// Deadline snapshots (ADR-026, slice A6, design sections 4 and 13): counts of
// the derived statuses once `due_at` passes, without any participant in them,
// taken once per deadline, and kept after the class is gone.

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.learn.enabled' => true]);
    learnHostedProjectDomain();
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2027-02-01 08:00:00'));

    $this->teacher = User::factory()->create(['name' => 'Bu Guru']);
    $this->host = learnHost($this->teacher, ['max_classroom_participants' => 50]);
    $this->classroom = learnClassroom($this->teacher, $this->host, ['name' => 'Kelas Web A', 'asks_student_number' => true]);
    $this->token = learnJoinToken($this->teacher, $this->classroom);
    $this->assignment = learnAssignment($this->teacher, $this->classroom, [
        'title' => 'Deploy halaman profil',
        'check_path' => '/health',
        'due_at' => CarbonImmutable::parse('2027-02-08 17:00:00'),
    ]);
    $this->mentor = User::factory()->create();
    addWorkspaceMember($this->host, $this->mentor, WorkspaceRole::Viewer);
    addClassroomStaff($this->classroom, $this->mentor, ClassroomStaffRole::Mentor);
});

/**
 * A participant who joined with a student number, with a linked project unless $link is false.
 *
 * @return array{0: User, 1: Project|null, 2: AssignmentSubmission|null}
 */
function snapshotParticipant(object $test, string $name, string $studentNumber, bool $link = true): array
{
    $user = User::factory()->create(['name' => $name]);
    $seat = learnJoin($user, $test->token, $studentNumber);

    if (! $link) {
        return [$user, null, null];
    }

    $project = Project::factory()->inWorkspace($seat, $user)->create();
    $test->actingAs($user, 'web')->putJson("/api/v1/app/assignments/{$test->assignment->id}/project", ['project_id' => $project->id])->assertOk();

    return [$user, $project, AssignmentSubmission::query()->where('project_id', $project->id)->sole()];
}

function snapshotCheck(AssignmentSubmission $submission, Deployment $deployment, AssignmentCheckResult $result, int $status): void
{
    AssignmentCheck::query()->create([
        'submission_id' => $submission->id,
        'deployment_id' => $deployment->id,
        'trigger' => AssignmentCheckTrigger::Deploy,
        'result' => $result,
        'http_status' => $status,
        'duration_ms' => 15,
        'checked_at' => now(),
    ]);
}

/**
 * Five participants, the smallest class whose counts are stored: healthy and submitted, failed build, unhealthy,
 * and two not started.
 *
 * @return list<User>
 */
function snapshotClass(object $test): array
{
    [$healthy, $healthyProject, $healthySubmission] = snapshotParticipant($test, 'Ani Sehat', 'NIM-1001');
    $deployment = learnDeployment($healthyProject, DeploymentStatus::Succeeded, 1);
    snapshotCheck($healthySubmission, $deployment, AssignmentCheckResult::Passed, 200);
    $test->actingAs($healthy, 'web')->postJson("/api/v1/app/assignments/{$test->assignment->id}/submission")->assertOk();

    [$failed, $failedProject] = snapshotParticipant($test, 'Budi Gagal', 'NIM-1002');
    learnDeployment($failedProject, DeploymentStatus::Failed, 1, ['failure_code' => 'runtime_build_failed']);

    [$unhealthy, $unhealthyProject, $unhealthySubmission] = snapshotParticipant($test, 'Caca Sakit', 'NIM-1003');
    $broken = learnDeployment($unhealthyProject, DeploymentStatus::Succeeded, 1);
    snapshotCheck($unhealthySubmission, $broken, AssignmentCheckResult::Failed, 500);

    [$idle] = snapshotParticipant($test, 'Dodi Diam', 'NIM-1004', link: false);
    [$quiet] = snapshotParticipant($test, 'Euis Diam', 'NIM-1005', link: false);

    return [$healthy, $failed, $unhealthy, $idle, $quiet];
}

test('nothing is taken before the deadline', function (): void {
    snapshotClass($this);

    $this->travelTo(CarbonImmutable::parse('2027-02-08 16:59:00'));
    $this->artisan('assignments:snapshot')->expectsOutput('Took 0 assignment snapshots.')->assertSuccessful();

    expect(AssignmentSnapshot::query()->count())->toBe(0);
});

test('once the deadline passes, the sweep records the derived counts', function (): void {
    snapshotClass($this);

    $this->travelTo(CarbonImmutable::parse('2027-02-08 17:01:00'));
    $this->artisan('assignments:snapshot')->expectsOutput('Took 1 assignment snapshots.')->assertSuccessful();

    $snapshot = AssignmentSnapshot::query()->sole();

    expect($snapshot->assignment_id)->toBe($this->assignment->id)
        ->and($snapshot->classroom_id)->toBe($this->classroom->id)
        ->and($snapshot->host_workspace_id)->toBe($this->host->id)
        ->and($snapshot->classroom_name)->toBe('Kelas Web A')
        ->and($snapshot->assignment_title)->toBe('Deploy halaman profil')
        ->and($snapshot->due_at->equalTo(CarbonImmutable::parse('2027-02-08 17:00:00')))->toBeTrue()
        ->and($snapshot->taken_at->equalTo(CarbonImmutable::parse('2027-02-08 17:01:00')))->toBeTrue()
        ->and($snapshot->participants_count)->toBe(5)
        ->and($snapshot->suppressed)->toBeFalse()
        ->and($snapshot->count(AssignmentParticipantStatus::Healthy))->toBe(1)
        ->and($snapshot->count(AssignmentParticipantStatus::Failed))->toBe(1)
        ->and($snapshot->count(AssignmentParticipantStatus::Unhealthy))->toBe(1)
        ->and($snapshot->count(AssignmentParticipantStatus::NotStarted))->toBe(2)
        ->and($snapshot->count(AssignmentParticipantStatus::InProgress))->toBe(0)
        ->and($snapshot->count(AssignmentParticipantStatus::Unchecked))->toBe(0)
        ->and($snapshot->failure_categories)->toBe(['build' => 1])
        ->and($snapshot->submitted_count)->toBe(1)
        ->and($snapshot->late_count)->toBe(0);

    // The same numbers as the live summary at that moment.
    $summary = $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/assignments/{$this->assignment->id}/summary")->assertOk()->json('data');

    $this->getJson("/api/v1/app/classrooms/{$this->classroom->id}/assignment-snapshots")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.participants_count', $summary['participants_count'])
        ->assertJsonPath('data.0.counts', $summary['counts'])
        ->assertJsonPath('data.0.failure_categories', $summary['failure_categories'])
        ->assertJsonPath('data.0.submitted_count', $summary['submitted_count'])
        ->assertJsonPath('data.0.late_count', $summary['late_count'])
        ->assertJsonPath('data.0.due_at', '2027-02-08T17:00:00+00:00');
});

test('a participant who moved the linked project out of the seat (#238) is counted as moved, in the class and admin totals', function (): void {
    snapshotClass($this);
    [$mover, $project] = snapshotParticipant($this, 'Fajar Pindah', 'NIM-1006');
    $this->actingAs($mover, 'web')->postJson("/api/v1/app/projects/{$project->id}/move-to-personal")->assertOk();

    $this->travelTo(CarbonImmutable::parse('2027-02-08 17:01:00'));
    app(TakeAssignmentSnapshotsAction::class)->handle();

    $snapshot = AssignmentSnapshot::query()->sole();

    expect($snapshot->participants_count)->toBe(6)
        ->and($snapshot->count(AssignmentParticipantStatus::Moved))->toBe(1)
        ->and($snapshot->count(AssignmentParticipantStatus::NotStarted))->toBe(2);

    $this->actingAs($this->teacher, 'web')
        ->getJson("/api/v1/app/classrooms/{$this->classroom->id}/assignment-snapshots")
        ->assertOk()
        ->assertJsonPath('data.0.counts.moved', 1)
        ->assertJsonPath('data.0.counts', $this->getJson("/api/v1/app/assignments/{$this->assignment->id}/summary")->json('data.counts'));

    $this->actingAs(adminApiAdmin(), 'web')
        ->getJson('/api/v1/admin/assignment-snapshots/totals')
        ->assertOk()
        ->assertJsonPath('data.participants_count', 6)
        ->assertJsonPath('data.counts.moved', 1);
});

test('a snapshot holds no participant: no such column, and nothing of theirs in the row or the JSON', function (): void {
    $participants = snapshotClass($this);

    $this->travelTo(CarbonImmutable::parse('2027-02-08 17:01:00'));
    app(TakeAssignmentSnapshotsAction::class)->handle();

    expect(Schema::getColumnListing('assignment_snapshots'))->toEqualCanonicalizing([
        'id', 'assignment_id', 'classroom_id', 'host_workspace_id', 'classroom_name', 'assignment_title',
        'due_at', 'taken_at', 'participants_count', 'suppressed', 'status_counts', 'failure_categories', 'submitted_count', 'late_count',
    ]);

    $row = json_encode(DB::table('assignment_snapshots')->sole(), JSON_THROW_ON_ERROR);
    $json = (string) $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/classrooms/{$this->classroom->id}/assignment-snapshots")->assertOk()->getContent();

    $enrollments = ClassroomEnrollment::query()->where('classroom_id', $this->classroom->id)->get();
    $submissions = AssignmentSubmission::query()->get();
    $projects = Project::query()->whereIn('id', $submissions->pluck('project_id')->filter())->get();
    $forbidden = [
        ...$enrollments->pluck('id'), ...$enrollments->pluck('seat_workspace_id')->filter(),
        ...$submissions->pluck('id'), ...$projects->pluck('id'), ...$projects->pluck('slug'),
        ...array_map(static fn (User $user): string => $user->name, $participants),
        ...array_map(static fn (User $user): string => $user->username, $participants),
        ...array_map(static fn (User $user): string => $user->email, $participants),
        'NIM-1001', 'NIM-1002', 'NIM-1003', 'NIM-1004', 'NIM-1005',
    ];

    foreach ($forbidden as $value) {
        expect($row)->not->toContain((string) $value)
            ->and($json)->not->toContain((string) $value);
    }

    expect(array_keys(json_decode($json, true)['data'][0]))->toBe([
        'id', 'assignment_id', 'classroom_id', 'host_workspace_id', 'classroom_name', 'assignment_title', 'due_at',
        'taken_at', 'participants_count', 'suppressed', 'counts', 'failure_categories', 'submitted_count', 'late_count',
    ]);
});

test('the sweep is idempotent: running it again, or the action twice, adds nothing', function (): void {
    snapshotClass($this);
    $this->travelTo(CarbonImmutable::parse('2027-02-08 17:01:00'));

    $action = app(TakeAssignmentSnapshotsAction::class);

    expect($action->handle())->toBe(1)
        ->and($action->handle())->toBe(0);

    $this->travelTo(CarbonImmutable::parse('2027-02-08 18:00:00'));
    $this->artisan('assignments:snapshot')->expectsOutput('Took 0 assignment snapshots.')->assertSuccessful();

    expect(AssignmentSnapshot::query()->count())->toBe(1);
});

test('the unique index refuses a second snapshot of the same deadline', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-02-08 17:01:00'));
    app(TakeAssignmentSnapshotsAction::class)->handle();
    $row = (array) DB::table('assignment_snapshots')->sole();

    expect(fn () => DB::table('assignment_snapshots')->insert([...$row, 'id' => (string) str()->uuid7()]))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('a deadline moved later gets its own snapshot, and the first one stays', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-02-08 17:01:00'));
    app(TakeAssignmentSnapshotsAction::class)->handle();

    $this->actingAs($this->teacher, 'web')
        ->patchJson("/api/v1/app/assignments/{$this->assignment->id}", ['due_at' => '2027-02-15T17:00:00+00:00'])
        ->assertOk();

    $this->travelTo(CarbonImmutable::parse('2027-02-15 17:00:30'));
    app(TakeAssignmentSnapshotsAction::class)->handle();

    expect(AssignmentSnapshot::query()->orderBy('due_at')->pluck('due_at')->map->toAtomString()->all())
        ->toBe(['2027-02-08T17:00:00+00:00', '2027-02-15T17:00:00+00:00']);
});

test('snapshots stay when the assignment, the class, and the host team are deleted', function (): void {
    $second = learnAssignment($this->teacher, $this->classroom, ['title' => 'Kedua', 'due_at' => CarbonImmutable::parse('2027-02-08 18:00:00')]);
    $this->travelTo(CarbonImmutable::parse('2027-02-08 18:01:00'));
    expect(app(TakeAssignmentSnapshotsAction::class)->handle())->toBe(2);

    $this->actingAs($this->teacher, 'web');
    $this->deleteJson("/api/v1/app/assignments/{$second->id}")->assertNoContent();

    $orphan = AssignmentSnapshot::query()->where('assignment_title', 'Kedua')->sole();
    expect($orphan->assignment_id)->toBeNull()
        ->and($orphan->classroom_id)->toBe($this->classroom->id);

    // The class has no participant, so its teacher can delete it.
    $this->deleteJson("/api/v1/app/classrooms/{$this->classroom->id}")->assertNoContent();

    expect(AssignmentSnapshot::query()->count())->toBe(2)
        ->and(AssignmentSnapshot::query()->whereNotNull('classroom_id')->count())->toBe(0)
        ->and(AssignmentSnapshot::query()->pluck('classroom_name')->unique()->all())->toBe(['Kelas Web A'])
        ->and(AssignmentSnapshot::query()->whereNotNull('host_workspace_id')->count())->toBe(2);

    $this->deleteJson("/api/v1/app/workspaces/{$this->host->id}")->assertSuccessful();

    expect(AssignmentSnapshot::query()->count())->toBe(2)
        ->and(AssignmentSnapshot::query()->whereNotNull('host_workspace_id')->count())->toBe(0);
});

test('the sweep skips a purged class, whose participant data is gone', function (): void {
    $this->classroom->update(['status' => ClassroomStatus::Purged]);
    $this->travelTo(CarbonImmutable::parse('2027-02-08 17:01:00'));

    expect(app(TakeAssignmentSnapshotsAction::class)->handle())->toBe(0);
});

test('a caller about to purge can snapshot one class first', function (): void {
    $other = learnClassroom($this->teacher, $this->host, ['name' => 'Kelas lain']);
    learnAssignment($this->teacher, $other, ['due_at' => CarbonImmutable::parse('2027-02-08 17:00:00')]);
    $this->travelTo(CarbonImmutable::parse('2027-02-08 17:01:00'));

    expect(app(TakeAssignmentSnapshotsAction::class)->handle($this->classroom->id))->toBe(1)
        ->and(AssignmentSnapshot::query()->sole()->classroom_id)->toBe($this->classroom->id);
});

test('every derived status has a count, so a status added later cannot be dropped silently', function (): void {
    snapshotClass($this);
    $this->travelTo(CarbonImmutable::parse('2027-02-08 17:01:00'));
    app(TakeAssignmentSnapshotsAction::class)->handle();

    expect(array_keys(AssignmentSnapshot::query()->sole()->status_counts))
        ->toBe(array_column(AssignmentParticipantStatus::cases(), 'value'));

    $counts = $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/classrooms/{$this->classroom->id}/assignment-snapshots")->json('data.0.counts');

    expect(array_keys($counts))->toEqualCanonicalizing(array_column(AssignmentParticipantStatus::cases(), 'value'));
});

test('teachers and mentors read the snapshots of their class; nobody else does', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-02-08 17:01:00'));
    app(TakeAssignmentSnapshotsAction::class)->handle();
    $url = "/api/v1/app/classrooms/{$this->classroom->id}/assignment-snapshots";

    $this->actingAs($this->teacher, 'web')->getJson($url)->assertOk()->assertJsonCount(1, 'data');
    $this->actingAs($this->mentor, 'web')->getJson($url)->assertOk()->assertJsonCount(1, 'data');

    // An owner of the host who is not staff.
    $owner = User::factory()->create();
    addWorkspaceMember($this->host, $owner, WorkspaceRole::Owner);
    $this->actingAs($owner, 'web')->getJson($url)->assertForbidden();

    // A teacher of another class.
    $otherTeacher = User::factory()->create();
    learnClassroom($otherTeacher, learnHost($otherTeacher));
    $this->actingAs($otherTeacher, 'web')->getJson($url)->assertForbidden();

    $this->app['auth']->forgetGuards();
    $this->getJson($url)->assertUnauthorized();
});

test('a participant cannot read the snapshots', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-02-01 09:00:00'));
    $participant = User::factory()->create();
    learnJoin($participant, $this->token, 'NIM-2001');

    $this->actingAs($participant, 'web')
        ->getJson("/api/v1/app/classrooms/{$this->classroom->id}/assignment-snapshots")
        ->assertForbidden();
});

test('flag off: the endpoint is a 404, and the sweep still counts so no deadline is lost', function (): void {
    config(['sakala.learn.enabled' => false]);
    $this->travelTo(CarbonImmutable::parse('2027-02-08 17:01:00'));

    $this->artisan('assignments:snapshot')->expectsOutput('Took 1 assignment snapshots.')->assertSuccessful();

    $this->actingAs($this->teacher, 'web')
        ->getJson("/api/v1/app/classrooms/{$this->classroom->id}/assignment-snapshots")
        ->assertNotFound();
});

test('regression R3: a class under five participants keeps only its count, never stored per status', function (int $participants): void {
    expect(AssignmentSnapshot::MIN_PARTICIPANTS)->toBe(5);

    for ($i = 1; $i <= $participants; $i++) {
        learnJoin(User::factory()->create(), $this->token, "NIM-30{$i}");
    }

    $this->travelTo(CarbonImmutable::parse('2027-02-08 17:01:00'));
    app(TakeAssignmentSnapshotsAction::class)->handle();

    $row = DB::table('assignment_snapshots')->sole();

    expect($row->participants_count)->toBe($participants)
        ->and((bool) $row->suppressed)->toBeTrue()
        ->and($row->status_counts)->toBeNull()
        ->and($row->failure_categories)->toBeNull()
        ->and($row->submitted_count)->toBeNull()
        ->and($row->late_count)->toBeNull();

    $this->actingAs($this->teacher, 'web')
        ->getJson("/api/v1/app/classrooms/{$this->classroom->id}/assignment-snapshots")
        ->assertOk()
        ->assertJsonPath('data.0.participants_count', $participants)
        ->assertJsonPath('data.0.suppressed', true)
        ->assertJsonPath('data.0.counts', null)
        ->assertJsonPath('data.0.failure_categories', null)
        ->assertJsonPath('data.0.submitted_count', null)
        ->assertJsonPath('data.0.late_count', null);
})->with(['no participant' => [0], 'one participant' => [1], 'four participants' => [4]]);

test('the sweep catches up on every deadline that passed, oldest first', function (): void {
    Assignment::query()->whereKey($this->assignment->id)->update(['due_at' => CarbonImmutable::parse('2027-02-02 00:00:00')]);
    $later = learnAssignment($this->teacher, $this->classroom, ['title' => 'Nanti', 'due_at' => CarbonImmutable::parse('2027-02-03 00:00:00')]);
    $this->travelTo(CarbonImmutable::parse('2027-02-04 00:00:00'));

    app(TakeAssignmentSnapshotsAction::class)->handle();

    expect(AssignmentSnapshot::query()->orderBy('due_at')->pluck('assignment_id')->all())->toBe([$this->assignment->id, $later->id]);
});
