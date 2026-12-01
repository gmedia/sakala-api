<?php

declare(strict_types=1);

use App\Enums\AssignmentCheckResult;
use App\Enums\AssignmentCheckTrigger;
use App\Enums\AssignmentParticipantStatus;
use App\Enums\ClassroomStaffRole;
use App\Enums\DeploymentStatus;
use App\Enums\WorkspaceRole;
use App\Models\AssignmentCheck;
use App\Models\AssignmentSubmission;
use App\Models\ClassroomEnrollment;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use App\Services\Learn\AssignmentProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

// The status of each participant, worked out when read, and the summary for
// staff (ADR-026, design section 6).

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.learn.enabled' => true]);
    learnHostedProjectDomain();
    Notification::fake();

    $this->teacher = User::factory()->create();
    $this->host = learnHost($this->teacher, ['max_classroom_participants' => 50]);
    $this->classroom = learnClassroom($this->teacher, $this->host, ['asks_student_number' => true]);
    $this->token = learnJoinToken($this->teacher, $this->classroom);
    $this->assignment = learnAssignment($this->teacher, $this->classroom, ['check_path' => '/health']);
    $this->mentor = User::factory()->create();
    addWorkspaceMember($this->host, $this->mentor, WorkspaceRole::Viewer);
    addClassroomStaff($this->classroom, $this->mentor, ClassroomStaffRole::Mentor);
});

/**
 * A participant with a linked project, or without one when $link is false.
 *
 * @return array{0: User, 1: Project|null, 2: AssignmentSubmission|null}
 */
function progressParticipant(object $test, string $name, bool $link = true): array
{
    $user = User::factory()->create(['name' => $name]);
    $seat = learnJoin($user, $test->token, 'NIM-'.$user->id);

    if (! $link) {
        return [$user, null, null];
    }

    $project = Project::factory()->inWorkspace($seat, $user)->create();
    $test->actingAs($user, 'web')->putJson("/api/v1/app/assignments/{$test->assignment->id}/project", ['project_id' => $project->id])->assertOk();

    return [$user, $project, AssignmentSubmission::query()->where('project_id', $project->id)->sole()];
}

function recordCheck(AssignmentSubmission $submission, Deployment $deployment, AssignmentCheckResult $result, ?int $status): AssignmentCheck
{
    return AssignmentCheck::query()->create([
        'submission_id' => $submission->id,
        'deployment_id' => $deployment->id,
        'trigger' => AssignmentCheckTrigger::Deploy,
        'result' => $result,
        'http_status' => $status,
        'duration_ms' => 12,
        'checked_at' => now(),
    ]);
}

test('statusOf covers every row of the design table', function (?DeploymentStatus $deployment, ?string $check, bool $sameDeployment, AssignmentParticipantStatus $expected): void {
    $latest = $deployment === null ? null : new Deployment(['status' => $deployment]);
    $latest?->forceFill(['id' => 'latest']);
    $lastCheck = $check === null ? null : new AssignmentCheck([
        'result' => AssignmentCheckResult::from($check),
        'deployment_id' => $sameDeployment ? 'latest' : 'older',
    ]);

    expect(AssignmentProgress::statusOf($latest, $lastCheck))->toBe($expected);
})->with([
    'not started: nothing deployed' => [null, null, true, AssignmentParticipantStatus::NotStarted],
    'in progress: queued' => [DeploymentStatus::Queued, null, true, AssignmentParticipantStatus::InProgress],
    'in progress: building' => [DeploymentStatus::Building, 'passed', false, AssignmentParticipantStatus::InProgress],
    'in progress: starting' => [DeploymentStatus::HealthChecking, null, true, AssignmentParticipantStatus::InProgress],
    'failed' => [DeploymentStatus::Failed, 'passed', false, AssignmentParticipantStatus::Failed],
    'unchecked: no check yet' => [DeploymentStatus::Succeeded, null, true, AssignmentParticipantStatus::Unchecked],
    'unchecked: only a check of an older deployment' => [DeploymentStatus::Succeeded, 'passed', false, AssignmentParticipantStatus::Unchecked],
    'unhealthy: check failed' => [DeploymentStatus::Succeeded, 'failed', true, AssignmentParticipantStatus::Unhealthy],
    'unhealthy: unreachable' => [DeploymentStatus::Succeeded, 'unreachable', true, AssignmentParticipantStatus::Unhealthy],
    'healthy' => [DeploymentStatus::Succeeded, 'passed', true, AssignmentParticipantStatus::Healthy],
]);

test('the summary counts every status and the most frequent failure categories, from real rows', function (): void {
    progressParticipant($this, 'Belum Tautkan', link: false);
    progressParticipant($this, 'Belum Deploy');

    [, $building] = progressParticipant($this, 'Sedang Build');
    learnDeployment($building, DeploymentStatus::Succeeded, 1);
    learnDeployment($building, DeploymentStatus::Building, 2);

    foreach (['Gagal Satu', 'Gagal Dua'] as $index => $name) {
        [, $broken] = progressParticipant($this, $name);
        learnDeployment($broken, DeploymentStatus::Failed, 1, ['failure_code' => 'runtime_build_failed']);
    }

    [, $timedOut] = progressParticipant($this, 'Gagal Waktu');
    learnDeployment($timedOut, DeploymentStatus::Failed, 1, ['failure_code' => 'runtime_timeout']);

    [, $cancelled, $cancelledSubmission] = progressParticipant($this, 'Batal Lalu Sehat');
    $live = learnDeployment($cancelled, DeploymentStatus::Succeeded, 1);
    learnDeployment($cancelled, DeploymentStatus::Cancelled, 2);
    recordCheck($cancelledSubmission, $live, AssignmentCheckResult::Passed, 200);

    [, $unchecked] = progressParticipant($this, 'Belum Dicek');
    learnDeployment($unchecked, DeploymentStatus::Succeeded, 1);

    [, $sick, $sickSubmission] = progressParticipant($this, 'Tidak Sehat');
    $sickDeployment = learnDeployment($sick, DeploymentStatus::Succeeded, 1);
    recordCheck($sickSubmission, $sickDeployment, AssignmentCheckResult::Unreachable, null);

    $response = $this->actingAs($this->mentor, 'web')->getJson("/api/v1/app/assignments/{$this->assignment->id}/summary")->assertOk();

    expect($response->json('data'))->toBe([
        'assignment_id' => $this->assignment->id,
        'participants_count' => 9,
        'counts' => ['not_started' => 2, 'moved' => 0, 'in_progress' => 1, 'failed' => 3, 'unchecked' => 1, 'unhealthy' => 1, 'healthy' => 1],
        'failure_categories' => [['category' => 'build', 'count' => 2], ['category' => 'timeout', 'count' => 1]],
        'submitted_count' => 0,
        'late_count' => 0,
    ]);
});

test('each participant row shows name, student number, status, URL, deployment, submission, and commits, never a grade', function (): void {
    [$student, $project] = progressParticipant($this, 'Ani');
    $live = learnDeployment($project, DeploymentStatus::Succeeded, 1);
    $this->actingAs($student, 'web')->postJson("/api/v1/app/assignments/{$this->assignment->id}/submission")->assertOk();
    $failed = learnDeployment($project, DeploymentStatus::Failed, 2, ['failure_code' => 'runtime_build_failed']);

    $row = $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/assignments/{$this->assignment->id}/participants")
        ->assertOk()
        ->json('data.0');

    expect(array_keys($row))->toBe(['enrollment_id', 'seat_workspace_id', 'account', 'student_number', 'progress'])
        ->and($row['account'])->toBe(['id' => $student->id, 'name' => 'Ani', 'username' => $student->username])
        ->and($row['student_number'])->toBe('NIM-'.$student->id)
        ->and($row['progress'])->toMatchArray([
            'status' => 'failed',
            'failure_category' => 'build',
            'check_url' => "https://{$project->slug}.sakala.app/health",
            'running_commit_sha' => $live->commit_sha,
            'submitted' => true,
            'submitted_deployment_id' => $live->id,
            'submitted_commit_sha' => $live->commit_sha,
            'late' => false,
            'last_check' => null,
        ])
        ->and($row['progress']['project'])->toBe([
            'id' => $project->id,
            'name' => $project->name,
            'public_url' => $project->publicUrl(),
            'runtime_status' => 'running',
            'repository_url' => $project->repository_url,
            'branch' => $project->branch,
        ])
        ->and($row['progress']['latest_deployment'])->toMatchArray(['id' => $failed->id, 'sequence' => 2, 'status' => 'failed', 'commit_sha' => $failed->commit_sha]);

    $json = json_encode($row, JSON_THROW_ON_ERROR);
    expect($json)->not->toMatch('/grade|score|nilai|"mark|comment|"point/i')
        ->and($json)->not->toContain($student->email);
});

test('the participant list is paginated and filters by status', function (): void {
    foreach (range(1, 3) as $n) {
        progressParticipant($this, "Peserta {$n}", link: false);
    }
    [, $project] = progressParticipant($this, 'Sudah Deploy');
    learnDeployment($project, DeploymentStatus::Succeeded, 1);

    $url = "/api/v1/app/assignments/{$this->assignment->id}/participants";
    $this->actingAs($this->teacher, 'web');

    $this->getJson("{$url}?per_page=2&page=2")->assertOk()
        ->assertJsonPath('meta.total', 4)
        ->assertJsonPath('meta.current_page', 2)
        ->assertJsonPath('data.0.account.name', 'Peserta 3')
        ->assertJsonCount(2, 'data');
    $this->getJson("{$url}?status=unchecked")->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.account.name', 'Sudah Deploy');
    $this->getJson("{$url}?status=graded")->assertUnprocessable()->assertJsonValidationErrors('status');
});

test('the summary and the participant list cost the same number of queries for 1 or 6 participants', function (): void {
    $queries = function (): array {
        $counts = [];

        foreach (['summary', 'participants'] as $endpoint) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/assignments/{$this->assignment->id}/{$endpoint}")->assertOk();
            $counts[$endpoint] = count(DB::getQueryLog());
            DB::disableQueryLog();
        }

        return $counts;
    };

    $add = function (int $n): void {
        [, $project, $submission] = progressParticipant($this, "Peserta {$n}");
        $deployment = learnDeployment($project, DeploymentStatus::Succeeded, 1);
        recordCheck($submission, $deployment, AssignmentCheckResult::Passed, 200);
        $this->actingAs(ClassroomEnrollment::query()->whereKey($submission->enrollment_id)->sole()->user, 'web')
            ->postJson("/api/v1/app/assignments/{$this->assignment->id}/submission")->assertOk();
    };

    $add(1);
    $one = $queries();

    foreach (range(2, 6) as $n) {
        $add($n);
    }

    expect($queries())->toBe($one);
});

test('a participant\'s own list costs the same number of queries for 1 or 4 assignments', function (): void {
    [$student, $project] = progressParticipant($this, 'Ani');
    learnDeployment($project, DeploymentStatus::Succeeded, 1);
    $url = "/api/v1/app/classrooms/{$this->classroom->id}/me/assignments";

    $count = function () use ($student, $url): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($student, 'web')->getJson($url)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    $one = $count();

    foreach (range(2, 4) as $n) {
        $other = learnAssignment($this->teacher, $this->classroom, ['title' => "Tugas {$n}"]);
        $extra = Project::factory()->inWorkspace(Project::query()->findOrFail($project->id)->workspace()->sole(), $student)->create();
        $this->actingAs($student, 'web')->putJson("/api/v1/app/assignments/{$other->id}/project", ['project_id' => $extra->id])->assertOk();
    }

    expect($count())->toBe($one);
});

test('regression: the progress project carries its repository and branch, and nothing else of the project', function (): void {
    [$student, $project] = progressParticipant($this, 'Ani');
    $project->update([
        'repository_url' => 'https://github.com/ani/profil',
        'branch' => 'tugas-1',
        'build_command' => 'npm run build -- --token=rahasia',
        'start_command' => 'node server.js',
    ]);
    $project->environmentVariables()->create(['key' => 'API_SECRET', 'encrypted_value' => 'rahasia-sekali', 'is_secret' => true]);
    learnDeployment($project, DeploymentStatus::Succeeded, 1);

    $staffRow = $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/assignments/{$this->assignment->id}/participants")->assertOk()->json('data.0.progress.project');
    $own = $this->actingAs($student, 'web')->getJson("/api/v1/app/assignments/{$this->assignment->id}/submission")->assertOk()->json('data.project');

    foreach ([$staffRow, $own] as $shown) {
        expect($shown)->toBe([
            'id' => $project->id,
            'name' => $project->name,
            'public_url' => $project->publicUrl(),
            'runtime_status' => 'running',
            'repository_url' => 'https://github.com/ani/profil',
            'branch' => 'tugas-1',
        ]);
        expect(json_encode($shown, JSON_THROW_ON_ERROR))->not->toContain('rahasia');
    }
});

test('staff read one participant\'s row, the same as in the list', function (): void {
    [$student, $project, $submission] = progressParticipant($this, 'Ani');
    $deployment = learnDeployment($project, DeploymentStatus::Succeeded, 1);
    recordCheck($submission, $deployment, AssignmentCheckResult::Passed, 200);
    progressParticipant($this, 'Budi', link: false);
    $enrollment = ClassroomEnrollment::query()->whereKey($submission->enrollment_id)->sole();
    $url = "/api/v1/app/assignments/{$this->assignment->id}/participants";

    foreach ([$this->teacher, $this->mentor] as $staff) {
        $listed = collect($this->actingAs($staff, 'web')->getJson($url)->assertOk()->json('data'))->firstWhere('enrollment_id', $enrollment->id);

        $this->actingAs($staff, 'web')->getJson("{$url}/{$enrollment->id}")
            ->assertOk()
            ->assertExactJson(['data' => $listed])
            ->assertJsonPath('data.account.name', 'Ani')
            ->assertJsonPath('data.student_number', 'NIM-'.$student->id)
            ->assertJsonPath('data.progress.status', 'healthy');
    }

    // Not started yet: the same row with nulls.
    $budi = ClassroomEnrollment::query()->whereHas('user', fn ($user) => $user->where('name', 'Budi'))->sole();
    $this->actingAs($this->teacher, 'web')->getJson("{$url}/{$budi->id}")
        ->assertOk()
        ->assertJsonPath('data.progress.status', 'not_started')
        ->assertJsonPath('data.progress.project', null);
});

test('one participant\'s row is for this class\'s staff only; other enrollments are the generic 404', function (): void {
    [$student, , $submission] = progressParticipant($this, 'Ani');
    [$other] = progressParticipant($this, 'Budi', link: false);
    $enrollmentId = $submission->enrollment_id;
    $url = "/api/v1/app/assignments/{$this->assignment->id}/participants";

    // The participant themself, another participant, a non-staff host owner, an outsider.
    $hostOwner = User::factory()->create();
    addWorkspaceMember($this->host, $hostOwner, WorkspaceRole::Owner);

    foreach ([$student, $other, $hostOwner, User::factory()->create()] as $user) {
        $this->actingAs($user, 'web')->getJson("{$url}/{$enrollmentId}")->assertForbidden();
    }

    // Staff of class B on the same host: refused on class A's assignment, and
    // class B's enrollment is not found through class A's assignment.
    $otherTeacher = User::factory()->create();
    addWorkspaceMember($this->host, $otherTeacher, WorkspaceRole::Member);
    $classB = learnClassroom($otherTeacher, $this->host, ['name' => 'Kelas B']);
    $assignmentB = learnAssignment($otherTeacher, $classB);
    $seatB = learnJoin(User::factory()->create(), learnJoinToken($otherTeacher, $classB));
    $enrollmentB = ClassroomEnrollment::query()->where('seat_workspace_id', $seatB->id)->sole();

    $this->actingAs($otherTeacher, 'web')->getJson("{$url}/{$enrollmentId}")->assertForbidden();
    $this->actingAs($otherTeacher, 'web')->getJson("/api/v1/app/assignments/{$assignmentB->id}/participants/{$enrollmentId}")
        ->assertNotFound()->assertJsonPath('message', 'Data tidak ditemukan.')->assertJsonMissingPath('code');
    $this->actingAs($this->teacher, 'web')->getJson("{$url}/{$enrollmentB->id}")
        ->assertNotFound()->assertJsonPath('message', 'Data tidak ditemukan.')->assertJsonMissingPath('code');

    // An invitation of this class, an unknown ID, and a malformed ID.
    learnInvite($this->teacher, $this->classroom, "nama,email,nim\nCitra,citra@example.test,C1\n");
    $invitation = ClassroomEnrollment::query()->where('invited_email', 'citra@example.test')->sole();

    foreach ([$invitation->id, (string) Str::uuid7()] as $id) {
        $this->actingAs($this->teacher, 'web')->getJson("{$url}/{$id}")
            ->assertNotFound()->assertJsonPath('message', 'Data tidak ditemukan.')->assertJsonMissingPath('code');
    }

    $this->actingAs($this->teacher, 'web')->getJson("{$url}/bukan-uuid")->assertNotFound();
});

test('the OpenAPI document gives the single participant row and the progress project repository', function (): void {
    config()->set('scramble.enabled', true);
    $document = $this->getJson('/docs/api.json')->assertOk()->json();
    $show = $document['paths']['/v1/app/assignments/{assignment}/participants/{enrollment}']['get'];
    $project = $document['components']['schemas']['AssignmentProgressResource']['properties']['project'];

    expect($show['responses'][200]['content']['application/json']['schema']['properties']['data']['$ref'])
        ->toBe('#/components/schemas/AssignmentParticipantResource')
        ->and(array_keys($project['properties']))->toBe(['id', 'name', 'public_url', 'runtime_status', 'repository_url', 'branch'])
        ->and($project['required'])->toBe(['id', 'name', 'public_url', 'runtime_status', 'repository_url', 'branch']);
});
