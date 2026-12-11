<?php

declare(strict_types=1);

use App\Enums\ClassroomStaffRole;
use App\Enums\FeedbackCategory;
use App\Enums\LearnSurveyQuestionTrend;
use App\Enums\LearnSurveyReuse;
use App\Enums\WorkspaceRole;
use App\Models\Feedback;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// The teacher survey at the end of a class (ADR-026, design section 13): three
// questions, stored as the teacher's `learn_pilot` feedback for the class.

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.learn.enabled' => true]);
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2027-02-01 08:00:00'));

    $this->teacher = User::factory()->create();
    $this->host = learnHost($this->teacher);
    $this->classroom = learnClassroom($this->teacher, $this->host, ['ends_at' => CarbonImmutable::parse('2027-03-01 00:00:00')]);
    $this->url = "/api/v1/app/classrooms/{$this->classroom->id}/survey";
    $this->answers = ['reuse' => 'yes', 'technical_questions' => 'fewer', 'suggestion' => 'Template Laravel juga, ya.'];
});

test('the survey stays closed while the class runs', function (): void {
    $this->actingAs($this->teacher, 'web')
        ->getJson($this->url)
        ->assertOk()
        ->assertExactJson(['data' => [
            'classroom_id' => $this->classroom->id,
            'opens_at' => '2027-03-01T00:00:00+00:00',
            'is_open' => false,
            'eligible' => true,
            'answered' => false,
            'reuse' => null,
            'technical_questions' => null,
            'suggestion' => null,
            'answered_at' => null,
            'updated_at' => null,
        ]]);

    $this->putJson($this->url, $this->answers)
        ->assertStatus(409)
        ->assertJsonPath('code', 'CLASSROOM_SURVEY_NOT_OPEN')
        ->assertJsonPath('opens_at', '2027-03-01T00:00:00+00:00');

    expect(Feedback::query()->count())->toBe(0);
});

test('once the class ends, its teacher answers, and the answer is a learn_pilot feedback row for the class', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-03-01 09:00:00'));

    $this->actingAs($this->teacher, 'web')
        ->putJson($this->url, $this->answers)
        ->assertOk()
        ->assertJsonPath('data.is_open', true)
        ->assertJsonPath('data.answered', true)
        ->assertJsonPath('data.reuse', 'yes')
        ->assertJsonPath('data.technical_questions', 'fewer')
        ->assertJsonPath('data.suggestion', 'Template Laravel juga, ya.')
        ->assertJsonPath('data.answered_at', '2027-03-01T09:00:00+00:00');

    $feedback = Feedback::query()->sole();

    expect($feedback->user_id)->toBe($this->teacher->id)
        ->and($feedback->category)->toBe(FeedbackCategory::LearnPilot)
        ->and($feedback->classroom_id)->toBe($this->classroom->id)
        ->and($feedback->survey_reuse)->toBe(LearnSurveyReuse::Yes)
        ->and($feedback->survey_question_trend)->toBe(LearnSurveyQuestionTrend::Fewer)
        ->and($feedback->message)->toBe('Template Laravel juga, ya.')
        ->and($feedback->consent)->toBeFalse();

    $this->getJson($this->url)->assertOk()->assertJsonPath('data.reuse', 'yes');
});

test('answering again changes the same row: one answer per teacher per class', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-03-01 09:00:00'));
    $this->actingAs($this->teacher, 'web')->putJson($this->url, $this->answers)->assertOk();

    $this->travelTo(CarbonImmutable::parse('2027-03-02 10:00:00'));
    $this->putJson($this->url, ['reuse' => 'maybe', 'technical_questions' => 'same', 'suggestion' => '  '])
        ->assertOk()
        ->assertJsonPath('data.reuse', 'maybe')
        ->assertJsonPath('data.technical_questions', 'same')
        ->assertJsonPath('data.suggestion', null)
        ->assertJsonPath('data.answered_at', '2027-03-01T09:00:00+00:00')
        ->assertJsonPath('data.updated_at', '2027-03-02T10:00:00+00:00');

    expect(Feedback::query()->count())->toBe(1)
        ->and(Feedback::query()->sole()->message)->toBe('');
});

test('a class ended early opens the survey at once', function (): void {
    $this->actingAs($this->teacher, 'web')
        ->patchJson("/api/v1/app/classrooms/{$this->classroom->id}", ['ends_at' => CarbonImmutable::now()->addMinute()->toAtomString()])
        ->assertOk();
    $this->travel(2)->minutes();

    $this->putJson($this->url, $this->answers)->assertOk();
});

test('only teachers of the class answer or read it', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-03-01 09:00:00'));

    $mentor = User::factory()->create();
    addWorkspaceMember($this->host, $mentor, WorkspaceRole::Member);
    addClassroomStaff($this->classroom, $mentor, ClassroomStaffRole::Mentor);

    $owner = User::factory()->create();
    addWorkspaceMember($this->host, $owner, WorkspaceRole::Owner);

    $otherTeacher = User::factory()->create();
    learnClassroom($otherTeacher, learnHost($otherTeacher));

    foreach ([$mentor, $owner, $otherTeacher] as $user) {
        $this->actingAs($user, 'web')->getJson($this->url)->assertForbidden();
        $this->actingAs($user, 'web')->putJson($this->url, $this->answers)->assertForbidden();
    }

    expect(Feedback::query()->count())->toBe(0);
});

test('a participant cannot answer the survey', function (): void {
    $participant = User::factory()->create();
    learnJoin($participant, learnJoinToken($this->teacher, $this->classroom));
    $this->travelTo(CarbonImmutable::parse('2027-03-01 09:00:00'));

    $this->actingAs($participant, 'web')->putJson($this->url, $this->answers)->assertForbidden();
});

test('the answers must be among the choices', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-03-01 09:00:00'));

    $this->actingAs($this->teacher, 'web')
        ->putJson($this->url, ['reuse' => 'sometimes', 'technical_questions' => 'less', 'suggestion' => str_repeat('a', 2001)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['reuse', 'technical_questions', 'suggestion']);

    $this->putJson($this->url, [])->assertUnprocessable()->assertJsonValidationErrors(['reuse', 'technical_questions']);
});

test('a mentor sending a bad body still gets 403, not the validation errors', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-03-01 09:00:00'));
    $mentor = User::factory()->create();
    addWorkspaceMember($this->host, $mentor, WorkspaceRole::Member);
    addClassroomStaff($this->classroom, $mentor, ClassroomStaffRole::Mentor);

    $this->actingAs($mentor, 'web')->putJson($this->url, [])->assertForbidden();
});

test('the general feedback form refuses the learn_pilot category', function (): void {
    $this->actingAs($this->teacher, 'web')
        ->postJson('/api/v1/app/feedback', ['category' => 'learn_pilot', 'message' => 'Mencoba lewat jalan lain', 'consent' => true])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['category']);

    expect(Feedback::query()->count())->toBe(0);
});

test('the database keeps one learn_pilot answer per teacher per class', function (): void {
    $row = ['user_id' => $this->teacher->id, 'classroom_id' => $this->classroom->id, 'category' => FeedbackCategory::LearnPilot, 'message' => '', 'consent' => false, 'survey_reuse' => LearnSurveyReuse::Yes, 'survey_question_trend' => LearnSurveyQuestionTrend::Same];
    Feedback::query()->create($row);

    // In a savepoint, so PostgreSQL keeps the test's transaction usable after the violation.
    expect(fn () => DB::transaction(fn () => Feedback::query()->create($row)))->toThrow(UniqueConstraintViolationException::class);

    // Other categories are not held by the index.
    Feedback::query()->create([...$row, 'category' => FeedbackCategory::General, 'survey_reuse' => null, 'survey_question_trend' => null]);
    Feedback::query()->create([...$row, 'category' => FeedbackCategory::General, 'survey_reuse' => null, 'survey_question_trend' => null]);

    expect(Feedback::query()->count())->toBe(3);
});

test('admins see the answers in the feedback list, and filter by learn_pilot', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-03-01 09:00:00'));
    $this->actingAs($this->teacher, 'web')->putJson($this->url, $this->answers)->assertOk();
    Feedback::factory()->create(['category' => FeedbackCategory::Bug]);

    $this->actingAs(adminApiAdmin(), 'web')
        ->getJson('/api/v1/admin/feedback?category=learn_pilot')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.category', 'learn_pilot')
        ->assertJsonPath('data.0.message', 'Template Laravel juga, ya.')
        ->assertJsonPath('data.0.survey', [
            'classroom_id' => $this->classroom->id,
            'classroom_name' => 'Pemrograman Web A',
            'reuse' => 'yes',
            'technical_questions' => 'fewer',
        ]);

    $this->getJson('/api/v1/admin/feedback?category=bug')->assertOk()->assertJsonPath('data.0.survey', null);
});

test('the answer stays when the class is deleted, without its class', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-03-01 09:00:00'));
    $this->actingAs($this->teacher, 'web')->putJson($this->url, $this->answers)->assertOk();

    $this->deleteJson("/api/v1/app/classrooms/{$this->classroom->id}")->assertNoContent();

    expect(Feedback::query()->sole()->classroom_id)->toBeNull();
});

test('flag off: the survey is a 404', function (): void {
    config(['sakala.learn.enabled' => false]);
    $this->travelTo(CarbonImmutable::parse('2027-03-01 09:00:00'));

    $this->actingAs($this->teacher, 'web')->getJson($this->url)->assertNotFound();
    $this->putJson($this->url, $this->answers)->assertNotFound();
});
