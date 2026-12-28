<?php

declare(strict_types=1);

use App\Actions\Assignment\LinkAssignmentProjectAction;
use App\Actions\Assignment\SubmitAssignmentAction;
use App\Actions\Deployment\CreateDeploymentAction;
use App\Data\Deployment\CreateDeploymentData;
use App\Enums\ClassroomStaffRole;
use App\Enums\DatabaseStatus;
use App\Enums\DeploymentStatus;
use App\Enums\RuntimeStatus;
use App\Enums\WorkspaceRole;
use App\Exceptions\Classroom\ProjectMovedException;
use App\Models\AuditEvent;
use App\Models\ClassroomEnrollment;
use App\Models\DatabaseAttachment;
use App\Models\Deployment;
use App\Models\LimitProfile;
use App\Models\ManagedDatabase;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Formatting\ByteSize;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

// A participant moves a project out of their class seat into their personal
// workspace (ADR-026, slice A5): what moves, what refuses, and who may.

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.learn.enabled' => true]);
    Queue::fake();
    Notification::fake();
    Http::fake();

    $this->teacher = User::factory()->create();
    $this->host = learnHost($this->teacher);
    $this->classroom = learnClassroom($this->teacher, $this->host);
    $this->token = learnJoinToken($this->teacher, $this->classroom);

    $this->participant = User::factory()->create();
    $this->seat = learnJoin($this->participant, $this->token);
    $this->personal = Workspace::query()->where('personal_user_id', $this->participant->id)->sole();
    $this->project = learnRunningProject($this->seat, $this->participant);
    $this->node = databaseNode();
    $this->database = ManagedDatabase::factory()->inWorkspace($this->seat)->onNode($this->node)->create(['name' => 'tugas-db', 'size_bytes' => 10 * ByteSize::BYTES_PER_MEGABYTE]);
    DatabaseAttachment::query()->create(['database_id' => $this->database->id, 'project_id' => $this->project->id]);
});

function moveProject(object $test, User $as, Project $project): TestResponse
{
    return $test->actingAs($as, 'web')->postJson("/api/v1/app/projects/{$project->id}/move-to-personal");
}

/** A profile on the participant's personal workspace. */
function personalProfile(object $test, array $limits): void
{
    $test->personal->update(['limit_profile_id' => LimitProfile::factory()->create($limits)->id]);
}

test('the owner of the seat moves a project with its database; slug, URL, and deployments stay', function (): void {
    $assignment = learnAssignment($this->teacher, $this->classroom);
    app(LinkAssignmentProjectAction::class)->handle($this->participant, $assignment, $this->project->id);
    app(SubmitAssignmentAction::class)->handle($this->participant, $assignment);
    $deployments = Deployment::query()->where('project_id', $this->project->id)->pluck('id')->all();
    $this->project->update(['search_hidden' => true]);

    moveProject($this, $this->participant, $this->project)
        ->assertOk()
        ->assertJsonPath('data.search_hidden', true)
        ->assertJsonPath('data.id', $this->project->id)
        ->assertJsonPath('data.workspace.id', $this->personal->id)
        ->assertJsonPath('data.slug', $this->project->slug);

    expect($this->project->refresh()->workspace_id)->toBe($this->personal->id)
        ->and($this->project->runtime_status)->toBe(RuntimeStatus::Running)
        ->and($this->database->refresh()->workspace_id)->toBe($this->personal->id)
        ->and(DatabaseAttachment::query()->where('project_id', $this->project->id)->value('database_id'))->toBe($this->database->id)
        ->and(Deployment::query()->where('project_id', $this->project->id)->pluck('id')->all())->toBe($deployments)
        ->and(AuditEvent::query()->where('action', 'project.moved')->sole()->metadata)->toMatchArray([
            'from_workspace_id' => $this->seat->id,
            'to_workspace_id' => $this->personal->id,
            'database_id' => $this->database->id,
            'released_submissions' => 1,
        ]);

    // The class staff no longer see the project; the assignment shows it was moved, with what was submitted.
    $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/projects/{$this->project->id}")->assertForbidden();
    $enrollment = ClassroomEnrollment::query()->where('user_id', $this->participant->id)->sole();
    $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/assignments/{$assignment->id}/participants/{$enrollment->id}")
        ->assertOk()
        ->assertJsonPath('data.progress.status', 'moved')
        ->assertJsonPath('data.progress.project', null)
        ->assertJsonPath('data.progress.submitted', true)
        ->assertJsonPath('data.progress.project_moved_at', now()->toAtomString());
    $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/assignments/{$assignment->id}/summary")
        ->assertJsonPath('data.counts.moved', 1);

    // The project deploys from the personal workspace now.
    app(CreateDeploymentAction::class)->handle($this->project->refresh(), $this->participant, new CreateDeploymentData(branch: 'main', commit_sha: str_repeat('c', 40)));
});

test('refused, with every limit that does not fit, and nothing moves', function (): void {
    personalProfile($this, ['max_projects' => 1, 'max_databases' => 1, 'max_database_storage_mb' => 5, 'max_active_containers' => 0]);
    Project::factory()->inWorkspace($this->personal, $this->participant)->create();

    moveProject($this, $this->participant, $this->project)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'PROJECT_MOVE_QUOTA_EXCEEDED')
        ->assertJsonPath('resources', [
            ['resource' => 'projects', 'limit' => 1, 'in_use' => 1, 'needed' => 1],
            ['resource' => 'active_containers', 'limit' => 0, 'in_use' => 0, 'needed' => 1],
            ['resource' => 'database_storage_mb', 'limit' => 5, 'in_use' => 0, 'needed' => 10],
        ]);

    expect($this->project->refresh()->workspace_id)->toBe($this->seat->id)
        ->and($this->database->refresh()->workspace_id)->toBe($this->seat->id)
        ->and(AuditEvent::query()->where('action', 'project.moved')->exists())->toBeFalse();
});

test('a personal workspace without database quota refuses the database, so the project does not move without it', function (): void {
    personalProfile($this, ['max_databases' => 0]);

    moveProject($this, $this->participant, $this->project)
        ->assertUnprocessable()
        ->assertJsonPath('resources.0', ['resource' => 'databases', 'limit' => 0, 'in_use' => 0, 'needed' => 1]);

    // Detaching the database first lets the project go alone; the database stays in the seat.
    DatabaseAttachment::query()->delete();
    moveProject($this, $this->participant, $this->project)->assertOk();
    expect($this->database->refresh()->workspace_id)->toBe($this->seat->id);
});

test('a sleeping project needs no container slot', function (): void {
    personalProfile($this, ['max_active_containers' => 0]);
    $this->project->update(['runtime_status' => RuntimeStatus::Sleeping]);

    moveProject($this, $this->participant, $this->project)->assertOk();
});

test('blocked while a deployment runs, while the database is shared, and while its name is taken', function (): void {
    learnDeployment($this->project, DeploymentStatus::Building, 2);
    moveProject($this, $this->participant, $this->project)
        ->assertConflict()
        ->assertJsonPath('code', 'PROJECT_MOVE_BLOCKED')
        ->assertJsonPath('reason', 'deployment_in_progress')
        ->assertJsonPath('resource_type', null);
    Deployment::query()->where('sequence', 2)->update(['status' => DeploymentStatus::Failed]);

    $other = Project::factory()->inWorkspace($this->seat, $this->participant)->create();
    DatabaseAttachment::query()->create(['database_id' => $this->database->id, 'project_id' => $other->id]);
    moveProject($this, $this->participant, $this->project)
        ->assertConflict()
        ->assertJsonPath('reason', 'resource_shared')
        ->assertJsonPath('resource_type', 'database')
        ->assertJsonPath('resource_name', 'tugas-db');
    DatabaseAttachment::query()->where('project_id', $other->id)->delete();

    ManagedDatabase::factory()->inWorkspace($this->personal)->onNode($this->node)->create(['name' => 'tugas-db', 'status' => DatabaseStatus::Ready]);
    moveProject($this, $this->participant, $this->project)
        ->assertConflict()
        ->assertJsonPath('reason', 'name_taken')
        ->assertJsonPath('resource_name', 'tugas-db');

    expect($this->project->refresh()->workspace_id)->toBe($this->seat->id);
});

test('only the owner of the seat moves, and only out of a class seat', function (): void {
    $mentor = User::factory()->create();
    addWorkspaceMember($this->host, $mentor, WorkspaceRole::Viewer);
    addClassroomStaff($this->classroom, $mentor, ClassroomStaffRole::Mentor);
    $classmate = User::factory()->create();
    learnJoin($classmate, $this->token);

    foreach ([$this->teacher, $mentor, $classmate, adminApiAdmin()] as $user) {
        moveProject($this, $user, $this->project)->assertForbidden();
    }

    $own = Project::factory()->inWorkspace($this->personal, $this->participant)->create();
    moveProject($this, $this->participant, $own)->assertForbidden();

    $team = teamWorkspace($this->participant);
    $teamProject = Project::factory()->inWorkspace($team, $this->participant)->create();
    moveProject($this, $this->participant, $teamProject)->assertForbidden();

    expect($this->project->refresh()->workspace_id)->toBe($this->seat->id);
});

test('signing in is required', function (): void {
    $this->postJson("/api/v1/app/projects/{$this->project->id}/move-to-personal")->assertUnauthorized();
});

test('the move stays open after the class ended, with Learn switched off', function (): void {
    $this->actingAs($this->teacher, 'web')->postJson("/api/v1/app/classrooms/{$this->classroom->id}/end")->assertOk();
    config(['sakala.learn.enabled' => false]);

    moveProject($this, $this->participant, $this->project)->assertOk();

    expect($this->project->refresh()->workspace_id)->toBe($this->personal->id);
});

test('a removed participant moves a project out of the seat', function (): void {
    $enrollment = ClassroomEnrollment::query()->where('user_id', $this->participant->id)->sole();
    $this->actingAs($this->teacher, 'web')->deleteJson("/api/v1/app/classrooms/{$this->classroom->id}/participants/{$enrollment->id}")->assertOk();

    moveProject($this, $this->participant, $this->project)->assertOk();
    expect($this->project->refresh()->workspace_id)->toBe($this->personal->id);
});

test('a deployment that read the project before it moved is refused with PROJECT_MOVED', function (): void {
    $stale = Project::query()->findOrFail($this->project->id);
    moveProject($this, $this->participant, $this->project)->assertOk();

    expect(fn () => app(CreateDeploymentAction::class)->handle($stale, $this->participant, new CreateDeploymentData(branch: 'main', commit_sha: str_repeat('d', 40))))
        ->toThrow(ProjectMovedException::class);
});

test('the move is documented with both codes', function (): void {
    config()->set('scramble.enabled', true);
    $document = $this->getJson('/docs/api.json')->assertOk()->json();
    $responses = $document['paths']['/v1/app/projects/{project}/move-to-personal']['post']['responses'];

    expect($responses)->toHaveKeys(['200', '403', '409', '422'])
        ->and(json_encode($responses[422]))->toContain('PROJECT_MOVE_QUOTA_EXCEEDED')
        ->and(json_encode($responses[409]))->toContain('PROJECT_MOVE_BLOCKED');
});
