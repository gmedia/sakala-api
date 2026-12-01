<?php

declare(strict_types=1);

use App\Enums\DeploymentStatus;
use App\Models\Assignment;
use App\Models\AssignmentSubmission;
use App\Models\AuditEvent;
use App\Models\ClassroomEnrollment;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

// A participant links a project from their own class seat and submits it
// (ADR-026, slice A3, decision 9).

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.learn.enabled' => true]);
    learnHostedProjectDomain();
    Notification::fake();

    $this->teacher = User::factory()->create();
    $this->host = learnHost($this->teacher);
    $this->classroom = learnClassroom($this->teacher, $this->host);
    $this->token = learnJoinToken($this->teacher, $this->classroom);

    $this->student = User::factory()->create();
    $this->seat = learnJoin($this->student, $this->token);
    $this->project = Project::factory()->inWorkspace($this->seat, $this->student)->create(['slug' => 'profil-ani']);

    $this->other = User::factory()->create();
    $this->otherSeat = learnJoin($this->other, $this->token);
    $this->otherProject = Project::factory()->inWorkspace($this->otherSeat, $this->other)->create();

    $this->dueAt = CarbonImmutable::now()->addDays(2);
    $this->assignment = learnAssignment($this->teacher, $this->classroom, ['due_at' => $this->dueAt, 'check_path' => '/health']);
});

function linkUrl(Assignment $assignment): string
{
    return "/api/v1/app/assignments/{$assignment->id}/project";
}

function submissionUrl(Assignment $assignment): string
{
    return "/api/v1/app/assignments/{$assignment->id}/submission";
}

test('a participant links a project from their own seat and sees it not started until it deploys', function (): void {
    $this->actingAs($this->student, 'web')->getJson(submissionUrl($this->assignment))
        ->assertOk()
        ->assertJsonPath('data.status', 'not_started')
        ->assertJsonPath('data.submission_id', null)
        ->assertJsonPath('data.project', null);

    $response = $this->actingAs($this->student, 'web')
        ->putJson(linkUrl($this->assignment), ['project_id' => $this->project->id])
        ->assertOk()
        ->assertJsonPath('data.status', 'not_started')
        ->assertJsonPath('data.project.id', $this->project->id)
        ->assertJsonPath('data.project.public_url', $this->project->publicUrl())
        ->assertJsonPath('data.check_url', 'https://profil-ani.sakala.app/health')
        ->assertJsonPath('data.submitted', false);

    // The exact shape: nothing that grades.
    expect(array_keys($response->json('data')))->toBe([
        'status', 'failure_category', 'submission_id', 'project', 'check_url', 'latest_deployment', 'running_commit_sha',
        'submitted', 'submitted_at', 'submitted_deployment_id', 'submitted_commit_sha', 'late', 'project_moved_at', 'last_check',
    ])->and(array_keys($response->json('data.project')))->toBe(['id', 'name', 'public_url', 'runtime_status', 'repository_url', 'branch']);

    expect(AuditEvent::query()->where('action', 'assignment.project_linked')->sole()->metadata)->toMatchArray([
        'assignment_id' => $this->assignment->id,
        'project_id' => $this->project->id,
        'previous_project_id' => null,
        'submission_cleared' => false,
    ]);

    // Linking the same project again changes nothing.
    $this->actingAs($this->student, 'web')->putJson(linkUrl($this->assignment), ['project_id' => $this->project->id])->assertOk();
    expect(AuditEvent::query()->where('action', 'assignment.project_linked')->count())->toBe(1);
});

test('a participant cannot link a project outside their own seat: another seat, their personal workspace, a team, or none', function (): void {
    $personal = Project::factory()->create(['user_id' => $this->student->id]);
    $team = Workspace::factory()->ownedBy($this->student)->create();
    $teamProject = Project::factory()->inWorkspace($team, $this->student)->create();
    $deleted = Project::factory()->inWorkspace($this->seat, $this->student)->create();
    $deleted->delete();

    foreach ([$this->otherProject->id, $personal->id, $teamProject->id, $deleted->id, '01900000-0000-7000-8000-000000000000'] as $id) {
        $this->actingAs($this->student, 'web')->putJson(linkUrl($this->assignment), ['project_id' => $id])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'ASSIGNMENT_PROJECT_INVALID');
    }

    expect(AssignmentSubmission::query()->count())->toBe(0);

    $this->actingAs($this->student, 'web')->putJson(linkUrl($this->assignment), ['project_id' => 'bukan-uuid'])
        ->assertUnprocessable()->assertJsonValidationErrors('project_id');
});

test('staff and outsiders cannot link or submit; participant A never reads participant B', function (): void {
    $outsider = User::factory()->create();

    foreach ([$this->teacher, $outsider] as $user) {
        $this->actingAs($user, 'web')->putJson(linkUrl($this->assignment), ['project_id' => $this->project->id])->assertForbidden();
        $this->actingAs($user, 'web')->postJson(submissionUrl($this->assignment))->assertForbidden();
        $this->actingAs($user, 'web')->getJson(submissionUrl($this->assignment))->assertForbidden();
        $this->actingAs($user, 'web')->getJson(submissionUrl($this->assignment).'/checks')->assertForbidden();
    }

    $this->actingAs($this->other, 'web')->putJson(linkUrl($this->assignment), ['project_id' => $this->otherProject->id])->assertOk();
    learnDeployment($this->otherProject, DeploymentStatus::Succeeded, 1);
    $this->actingAs($this->other, 'web')->postJson(submissionUrl($this->assignment))->assertOk();

    // A's own view knows nothing of B's submission, and the staff endpoints are closed to A.
    $this->actingAs($this->student, 'web')->getJson(submissionUrl($this->assignment))
        ->assertOk()->assertJsonPath('data.submission_id', null)->assertJsonPath('data.submitted', false);
    $enrollmentB = ClassroomEnrollment::query()->where('user_id', $this->other->id)->value('id');
    $this->actingAs($this->student, 'web')->getJson("/api/v1/app/assignments/{$this->assignment->id}/participants")->assertForbidden();
    $this->actingAs($this->student, 'web')->getJson("/api/v1/app/assignments/{$this->assignment->id}/participants/{$enrollmentB}/checks")->assertForbidden();
    $this->actingAs($this->student, 'web')->getJson("/api/v1/app/assignments/{$this->assignment->id}/summary")->assertForbidden();
    $this->actingAs($this->student, 'web')->postJson("/api/v1/app/assignments/{$this->assignment->id}/checks")->assertForbidden();
});

test('a project serves one assignment, and the unique index backs the check', function (): void {
    $second = learnAssignment($this->teacher, $this->classroom, ['title' => 'Kedua']);
    $this->actingAs($this->student, 'web')->putJson(linkUrl($this->assignment), ['project_id' => $this->project->id])->assertOk();

    $this->actingAs($this->student, 'web')->putJson(linkUrl($second), ['project_id' => $this->project->id])
        ->assertConflict()
        ->assertJsonPath('code', 'ASSIGNMENT_PROJECT_TAKEN')
        ->assertJsonPath('assignment_id', $this->assignment->id);

    $enrollment = ClassroomEnrollment::query()->where('user_id', $this->student->id)->value('id');
    expect(fn () => AssignmentSubmission::query()->create(['assignment_id' => $second->id, 'enrollment_id' => $enrollment, 'project_id' => $this->project->id]))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('submitting records the active deployment, its commit, and the time, and may happen while the check fails', function (): void {
    $this->actingAs($this->student, 'web')->postJson(submissionUrl($this->assignment))
        ->assertConflict()->assertJsonPath('code', 'ASSIGNMENT_PROJECT_MISSING');

    $this->actingAs($this->student, 'web')->putJson(linkUrl($this->assignment), ['project_id' => $this->project->id])->assertOk();
    $this->actingAs($this->student, 'web')->postJson(submissionUrl($this->assignment))
        ->assertConflict()->assertJsonPath('code', 'ASSIGNMENT_NOTHING_DEPLOYED');

    $live = learnDeployment($this->project, DeploymentStatus::Succeeded, 1);
    learnDeployment($this->project, DeploymentStatus::Failed, 2);

    $this->actingAs($this->student, 'web')->postJson(submissionUrl($this->assignment))
        ->assertOk()
        ->assertJsonPath('data.submitted', true)
        ->assertJsonPath('data.submitted_at', CarbonImmutable::now()->toAtomString())
        ->assertJsonPath('data.submitted_deployment_id', $live->id)
        ->assertJsonPath('data.submitted_commit_sha', $live->commit_sha)
        ->assertJsonPath('data.running_commit_sha', $live->commit_sha)
        ->assertJsonPath('data.late', false)
        ->assertJsonPath('data.status', 'failed');

    // Submitting again overwrites the row and is audited each time.
    $this->travel(5)->minutes();
    $this->actingAs($this->student, 'web')->postJson(submissionUrl($this->assignment))->assertOk();

    expect(AssignmentSubmission::query()->count())->toBe(1)
        ->and(AuditEvent::query()->where('action', 'assignment.submitted')->pluck('metadata')->pluck('resubmitted')->all())->toBe([false, true]);
});

test('late is decided by the time of the request, also when the deployment is still queued at the due date', function (): void {
    $this->actingAs($this->student, 'web')->putJson(linkUrl($this->assignment), ['project_id' => $this->project->id])->assertOk();
    $live = learnDeployment($this->project, DeploymentStatus::Succeeded, 1);
    $queued = learnDeployment($this->project, DeploymentStatus::Queued, 2, ['commit_sha' => null]);

    // One minute before the due date, with the new deployment still in the queue.
    $this->travelTo($this->dueAt->subMinute());
    $this->actingAs($this->student, 'web')->postJson(submissionUrl($this->assignment))
        ->assertOk()
        ->assertJsonPath('data.submitted_deployment_id', $queued->id)
        ->assertJsonPath('data.submitted_commit_sha', null)
        ->assertJsonPath('data.running_commit_sha', $live->commit_sha)
        ->assertJsonPath('data.late', false)
        ->assertJsonPath('data.status', 'in_progress');

    // The build finishes after the due date: still on time, and the commit shows once known.
    $this->travelTo($this->dueAt->addHour());
    $queued->update(['status' => DeploymentStatus::Succeeded, 'commit_sha' => str_repeat('a', 40)]);
    $this->project->update(['active_deployment_id' => $queued->id]);

    $this->actingAs($this->student, 'web')->getJson(submissionUrl($this->assignment))
        ->assertOk()
        ->assertJsonPath('data.late', false)
        ->assertJsonPath('data.submitted_commit_sha', str_repeat('a', 40));

    // Submitting again after the due date is late.
    $this->actingAs($this->student, 'web')->postJson(submissionUrl($this->assignment))->assertOk()->assertJsonPath('data.late', true);
});

test('after the due date a submission is refused when the assignment takes no late work', function (): void {
    $this->assignment->update(['allows_late' => false]);
    $this->actingAs($this->student, 'web')->putJson(linkUrl($this->assignment), ['project_id' => $this->project->id])->assertOk();
    learnDeployment($this->project, DeploymentStatus::Succeeded, 1);

    $this->travelTo($this->dueAt->addSecond());

    $this->actingAs($this->student, 'web')->postJson(submissionUrl($this->assignment))
        ->assertConflict()
        ->assertJsonPath('code', 'ASSIGNMENT_PAST_DUE')
        ->assertJsonPath('due_at', $this->dueAt->toAtomString());

    expect(AssignmentSubmission::query()->sole()->submitted_at)->toBeNull();
});

test('linking another project clears a submission, and an ended class refuses linking and submitting', function (): void {
    $this->actingAs($this->student, 'web')->putJson(linkUrl($this->assignment), ['project_id' => $this->project->id])->assertOk();
    learnDeployment($this->project, DeploymentStatus::Succeeded, 1);
    $this->actingAs($this->student, 'web')->postJson(submissionUrl($this->assignment))->assertOk();

    $another = Project::factory()->inWorkspace($this->seat, $this->student)->create();
    $this->actingAs($this->student, 'web')->putJson(linkUrl($this->assignment), ['project_id' => $another->id])
        ->assertOk()
        ->assertJsonPath('data.submitted', false)
        ->assertJsonPath('data.submitted_deployment_id', null);

    expect(AuditEvent::query()->where('action', 'assignment.project_linked')->latest('id')->first()->metadata)->toMatchArray([
        'project_id' => $another->id,
        'previous_project_id' => $this->project->id,
        'submission_cleared' => true,
    ]);

    $this->travelTo($this->classroom->ends_at->addMinute());
    $this->actingAs($this->student, 'web')->putJson(linkUrl($this->assignment), ['project_id' => $this->project->id])
        ->assertConflict()->assertJsonPath('code', 'CLASSROOM_ARCHIVED');
    $this->actingAs($this->student, 'web')->postJson(submissionUrl($this->assignment))
        ->assertConflict()->assertJsonPath('code', 'CLASSROOM_ARCHIVED');
    // Reading stays open.
    $this->actingAs($this->student, 'web')->getJson(submissionUrl($this->assignment))->assertOk();
});

test('the participant list shows every assignment in order with only the caller\'s own progress', function (): void {
    $second = learnAssignment($this->teacher, $this->classroom, ['title' => 'Kedua', 'template_repository' => 'gmedia/sakala-examples']);
    $this->actingAs($this->student, 'web')->putJson(linkUrl($second), ['project_id' => $this->project->id])->assertOk();
    $this->actingAs($this->other, 'web')->putJson(linkUrl($this->assignment), ['project_id' => $this->otherProject->id])->assertOk();

    $response = $this->actingAs($this->student, 'web')->getJson("/api/v1/app/classrooms/{$this->classroom->id}/me/assignments")->assertOk();

    expect($response->json('data.*.assignment.title'))->toBe(['Deploy halaman profil', 'Kedua'])
        ->and($response->json('data.0.progress.project'))->toBeNull()
        ->and($response->json('data.1.progress.project.id'))->toBe($this->project->id)
        ->and($response->json('data.1.assignment.template_generate_url'))->toBe('https://github.com/gmedia/sakala-examples/generate')
        ->and(array_keys($response->json('data.0')))->toBe(['assignment', 'progress']);

    $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/classrooms/{$this->classroom->id}/me/assignments")->assertForbidden();
});
