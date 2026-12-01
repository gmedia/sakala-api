<?php

declare(strict_types=1);

use App\Enums\AssignmentCheckResult;
use App\Enums\AssignmentCheckTrigger;
use App\Enums\ClassroomStaffRole;
use App\Enums\DeploymentStatus;
use App\Enums\WorkspaceRole;
use App\Models\AssignmentCheck;
use App\Models\AssignmentSubmission;
use App\Models\ClassroomEnrollment;
use App\Models\Project;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

// The account export with Learn data (ADR-026, slice A6, design section 9):
// a participant gets their own places in classes, student number,
// submissions, and checks; staff get the classes they teach; nobody gets
// another participant's data.

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.learn.enabled' => true]);
    learnHostedProjectDomain();
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2027-02-01 08:00:00'));

    $this->teacher = User::factory()->create();
    $this->host = learnHost($this->teacher);
    $this->classroom = learnClassroom($this->teacher, $this->host, ['name' => 'Kelas Web A', 'asks_student_number' => true]);
    $token = learnJoinToken($this->teacher, $this->classroom);
    $this->assignment = learnAssignment($this->teacher, $this->classroom, ['title' => 'Halaman profil', 'check_path' => '/health']);

    $this->mentor = User::factory()->create();
    addWorkspaceMember($this->host, $this->mentor, WorkspaceRole::Viewer);
    addClassroomStaff($this->classroom, $this->mentor, ClassroomStaffRole::Mentor);

    $this->ani = User::factory()->create(['name' => 'Ani Peserta']);
    $aniSeat = learnJoin($this->ani, $token, 'NIM-ANI-01');
    $this->budi = User::factory()->create(['name' => 'Budi Peserta']);
    $budiSeat = learnJoin($this->budi, $token, 'NIM-BUDI-02');

    // Both link a project and deploy; only Ani's project is checked.
    $this->aniProject = Project::factory()->inWorkspace($aniSeat, $this->ani)->create();
    $this->actingAs($this->ani, 'web')->putJson("/api/v1/app/assignments/{$this->assignment->id}/project", ['project_id' => $this->aniProject->id])->assertOk();
    $deployment = learnDeployment($this->aniProject, DeploymentStatus::Succeeded, 1);
    $this->actingAs($this->ani, 'web')->postJson("/api/v1/app/assignments/{$this->assignment->id}/submission")->assertOk();
    AssignmentCheck::query()->create([
        'submission_id' => AssignmentSubmission::query()->where('project_id', $this->aniProject->id)->sole()->id,
        'deployment_id' => $deployment->id,
        'trigger' => AssignmentCheckTrigger::Deploy,
        'result' => AssignmentCheckResult::Passed,
        'http_status' => 200,
        'duration_ms' => 42,
        'checked_at' => now(),
    ]);

    $this->budiProject = Project::factory()->inWorkspace($budiSeat, $this->budi)->create();
    $this->actingAs($this->budi, 'web')->putJson("/api/v1/app/assignments/{$this->assignment->id}/project", ['project_id' => $this->budiProject->id])->assertOk();
    learnDeployment($this->budiProject, DeploymentStatus::Succeeded, 1);
    $this->actingAs($this->budi, 'web')->postJson("/api/v1/app/assignments/{$this->assignment->id}/submission")->assertOk();
});

test('a participant exports their own place, student number, submission, and checks', function (): void {
    $response = $this->actingAs($this->ani, 'web')->getJson(route('api.v1.auth.account.export'))->assertOk();

    $response->assertJsonCount(1, 'data.account.classroom_enrollments')
        ->assertJsonPath('data.account.classroom_enrollments.0.classroom_id', $this->classroom->id)
        ->assertJsonPath('data.account.classroom_enrollments.0.classroom_name', 'Kelas Web A')
        ->assertJsonPath('data.account.classroom_enrollments.0.status', 'active')
        ->assertJsonPath('data.account.classroom_enrollments.0.student_number', 'NIM-ANI-01')
        ->assertJsonPath('data.account.classroom_enrollments.0.joined_at', '2027-02-01T08:00:00+00:00')
        ->assertJsonCount(1, 'data.account.classroom_enrollments.0.submissions')
        ->assertJsonPath('data.account.classroom_enrollments.0.submissions.0.assignment_id', $this->assignment->id)
        ->assertJsonPath('data.account.classroom_enrollments.0.submissions.0.assignment_title', 'Halaman profil')
        ->assertJsonPath('data.account.classroom_enrollments.0.submissions.0.project_id', $this->aniProject->id)
        ->assertJsonPath('data.account.classroom_enrollments.0.submissions.0.late', false)
        ->assertJsonPath('data.account.classroom_enrollments.0.submissions.0.checks.0.result', 'passed')
        ->assertJsonPath('data.account.classroom_enrollments.0.submissions.0.checks.0.http_status', 200)
        ->assertJsonPath('data.account.classroom_enrollments.0.submissions.0.checks.0.duration_ms', 42)
        ->assertJsonPath('data.account.classroom_staff', []);
});

test('regression: the export holds only the own student number, never another participant\'s data', function (): void {
    $raw = (string) $this->actingAs($this->ani, 'web')->getJson(route('api.v1.auth.account.export'))->assertOk()->getContent();
    $budiEnrollment = ClassroomEnrollment::query()->where('user_id', $this->budi->id)->sole();
    $budiSubmission = AssignmentSubmission::query()->where('enrollment_id', $budiEnrollment->id)->sole();

    expect($raw)->toContain('NIM-ANI-01');

    foreach (['NIM-BUDI-02', 'Budi Peserta', $this->budi->username, $this->budi->email, $budiEnrollment->id, (string) $budiEnrollment->seat_workspace_id, $budiSubmission->id, $this->budiProject->id, $this->budiProject->slug] as $value) {
        expect($raw)->not->toContain($value);
    }
});

test('a teacher exports the classes they teach without any participant', function (): void {
    $response = $this->actingAs($this->teacher, 'web')->getJson(route('api.v1.auth.account.export'))->assertOk();

    $response->assertJsonCount(1, 'data.account.classroom_staff')
        ->assertJsonPath('data.account.classroom_staff.0.classroom_id', $this->classroom->id)
        ->assertJsonPath('data.account.classroom_staff.0.classroom_name', 'Kelas Web A')
        ->assertJsonPath('data.account.classroom_staff.0.host_workspace_id', $this->host->id)
        ->assertJsonPath('data.account.classroom_staff.0.classroom_status', 'active')
        ->assertJsonPath('data.account.classroom_staff.0.role', 'teacher')
        ->assertJsonPath('data.account.classroom_enrollments', []);

    $raw = (string) $response->getContent();
    $enrollments = ClassroomEnrollment::query()->where('classroom_id', $this->classroom->id)->get();

    foreach (['NIM-ANI-01', 'NIM-BUDI-02', 'Ani Peserta', 'Budi Peserta', $this->ani->email, $this->budi->email, ...$enrollments->pluck('id'), $this->aniProject->id, $this->budiProject->id] as $value) {
        expect($raw)->not->toContain((string) $value);
    }
});

test('a mentor exports the classes they mentor', function (): void {
    $this->actingAs($this->mentor, 'web')
        ->getJson(route('api.v1.auth.account.export'))
        ->assertOk()
        ->assertJsonPath('data.account.classroom_staff.0.role', 'mentor')
        ->assertJsonMissing(['student_number' => 'NIM-ANI-01']);
});

test('the teacher survey answer is in the teacher\'s export with its class', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-06-01 00:00:00'));
    $this->actingAs($this->teacher, 'web')
        ->putJson("/api/v1/app/classrooms/{$this->classroom->id}/survey", ['reuse' => 'no', 'technical_questions' => 'more', 'suggestion' => null])
        ->assertOk();

    $this->getJson(route('api.v1.auth.account.export'))
        ->assertOk()
        ->assertJsonPath('data.feedback.0.category', 'learn_pilot')
        ->assertJsonPath('data.feedback.0.classroom_id', $this->classroom->id)
        ->assertJsonPath('data.feedback.0.survey_reuse', 'no')
        ->assertJsonPath('data.feedback.0.survey_technical_questions', 'more')
        ->assertJsonPath('data.feedback.0.message', '');
});
