<?php

declare(strict_types=1);

use App\Actions\Assignment\TakeAssignmentSnapshotsAction;
use App\Actions\Classroom\DeleteClassroomAction;
use App\Actions\Classroom\SaveClassroomSurveyAction;
use App\Data\Learn\ClassroomSurveyAnswerData;
use App\Enums\FeedbackCategory;
use App\Enums\LearnSurveyQuestionTrend;
use App\Enums\LearnSurveyReuse;
use App\Models\AssignmentSnapshot;
use App\Models\Feedback;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

// Learn pilot metrics under concurrent writers (ADR-026, slice A6), on
// PostgreSQL. The snapshot insert takes FOR KEY SHARE on the host, the class,
// and the assignment in the class lock order, so deleting the class either
// waits for it or goes first; two first survey answers end as one row.

beforeEach(function (): void {
    concurrencyRequiresPostgres();

    $this->artisan('migrate:fresh');
    config(['sakala.learn.enabled' => true]);
    Notification::fake();

    $this->teacher = User::factory()->create();
    $this->host = learnHost($this->teacher);
    $this->classroom = learnClassroom($this->teacher, $this->host, ['ends_at' => CarbonImmutable::now()->addDays(10)]);
    $this->assignment = learnAssignment($this->teacher, $this->classroom, ['due_at' => CarbonImmutable::now()->addDay()]);
});

test('a snapshot being taken makes deleting the class wait at the host; the class goes afterwards and the snapshot stays', function (): void {
    $this->travel(2)->days();
    $delete = app(DeleteClassroomAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => expect(app(TakeAssignmentSnapshotsAction::class)->handle())->toBe(1),
        fn () => $delete->handle($this->teacher, $this->classroom),
    );

    expect(lockTimeoutTable($blocked))->toBe('workspaces');

    $delete->handle($this->teacher, $this->classroom);

    $snapshot = AssignmentSnapshot::query()->sole();

    expect($snapshot->classroom_id)->toBeNull()
        ->and($snapshot->assignment_id)->toBeNull()
        ->and($snapshot->host_workspace_id)->toBe($this->host->id);
});

test('deleting the class first makes the snapshot wait at the host, then take nothing', function (): void {
    $this->travel(2)->days();
    $take = app(TakeAssignmentSnapshotsAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => app(DeleteClassroomAction::class)->handle($this->teacher, $this->classroom),
        fn () => $take->handle(),
    );

    expect(lockTimeoutTable($blocked))->toBe('workspaces')
        ->and($take->handle())->toBe(0)
        ->and(AssignmentSnapshot::query()->count())->toBe(0);
});

test('two first survey answers at once: the second waits on the unique index, then changes the same row', function (): void {
    $this->travel(11)->days();
    $save = app(SaveClassroomSurveyAction::class);
    $first = new ClassroomSurveyAnswerData(LearnSurveyReuse::Yes, LearnSurveyQuestionTrend::Fewer, null);
    $second = new ClassroomSurveyAnswerData(LearnSurveyReuse::No, LearnSurveyQuestionTrend::More, 'Kedua');

    whileTransactionHoldsLocks(
        fn () => $save->handle($this->teacher, $this->classroom, $first),
        fn () => $save->handle($this->teacher, $this->classroom, $second),
    );

    $save->handle($this->teacher, $this->classroom, $second);

    $answer = Feedback::query()->where('category', FeedbackCategory::LearnPilot)->sole();

    expect($answer->survey_reuse)->toBe(LearnSurveyReuse::No)
        ->and($answer->message)->toBe('Kedua');
});

test('the snapshot migration refuses to roll back while snapshots or survey answers exist, and rolls back and forward without them', function (): void {
    $path = 'database/migrations/2026_12_01_000003_create_assignment_snapshots_and_learn_survey.php';
    $this->travel(11)->days();
    app(TakeAssignmentSnapshotsAction::class)->handle();
    app(SaveClassroomSurveyAction::class)->handle($this->teacher, $this->classroom, new ClassroomSurveyAnswerData(LearnSurveyReuse::Maybe, LearnSurveyQuestionTrend::Same, null));

    expect(fn () => $this->artisan('migrate:rollback', ['--path' => $path]))
        ->toThrow(RuntimeException::class, '1 assignment snapshot(s) and 1 learn_pilot survey answer(s)');
    expect(Schema::hasTable('assignment_snapshots'))->toBeTrue();

    AssignmentSnapshot::query()->delete();
    Feedback::query()->delete();
    $this->artisan('migrate:rollback', ['--path' => $path])->assertSuccessful();

    expect(Schema::hasTable('assignment_snapshots'))->toBeFalse()
        ->and(Schema::hasColumn('feedbacks', 'classroom_id'))->toBeFalse()
        ->and(Schema::hasColumn('feedbacks', 'survey_reuse'))->toBeFalse();

    $this->artisan('migrate')->assertSuccessful();

    expect(Schema::hasTable('assignment_snapshots'))->toBeTrue()
        ->and(Schema::hasColumn('feedbacks', 'survey_question_trend'))->toBeTrue();
});
