<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Data\Learn\ClassroomSurveyAnswerData;
use App\Enums\FeedbackCategory;
use App\Exceptions\Classroom\ClassroomSurveyNotOpenException;
use App\Models\Classroom;
use App\Models\Feedback;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Stores a teacher's answers to the end-of-class survey (ADR-026, design
 * section 13) as their `learn_pilot` feedback row for the class: one per
 * teacher per class, changed in place when answered again. The suggestion is
 * the row's `message` (empty when none); `consent` stays false, since the
 * survey asks nothing about being contacted. An admin's `status` is kept.
 *
 * The partial unique index `feedbacks_learn_pilot_unique (user_id,
 * classroom_id) WHERE category = 'learn_pilot'` holds the invariant. Two
 * first answers at the same moment both find no row; the loser of the insert
 * hits the index, and the second attempt updates the winner's row.
 */
final class SaveClassroomSurveyAction
{
    private const ATTEMPTS = 2;

    /** @throws ClassroomSurveyNotOpenException */
    public function handle(User $teacher, Classroom $classroom, ClassroomSurveyAnswerData $data): Feedback
    {
        if (! $classroom->hasEnded()) {
            throw new ClassroomSurveyNotOpenException($classroom->ends_at->toAtomString());
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(fn (): Feedback => $this->save($teacher, $classroom, $data));
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= self::ATTEMPTS) {
                    throw $exception;
                }
            }
        }
    }

    /** The teacher's answer for the class, if any. */
    public static function answerOf(User $teacher, Classroom $classroom): ?Feedback
    {
        return Feedback::query()
            ->where('user_id', $teacher->id)
            ->where('classroom_id', $classroom->id)
            ->where('category', FeedbackCategory::LearnPilot)
            ->first();
    }

    private function save(User $teacher, Classroom $classroom, ClassroomSurveyAnswerData $data): Feedback
    {
        $answers = [
            'survey_reuse' => $data->reuse,
            'survey_question_trend' => $data->questionTrend,
            'message' => $data->suggestion ?? '',
        ];

        $existing = Feedback::query()
            ->where('user_id', $teacher->id)
            ->where('classroom_id', $classroom->id)
            ->where('category', FeedbackCategory::LearnPilot)
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            $existing->update($answers);

            return $existing;
        }

        return Feedback::query()->create([
            'user_id' => $teacher->id,
            'classroom_id' => $classroom->id,
            'category' => FeedbackCategory::LearnPilot,
            'consent' => false,
            ...$answers,
        ]);
    }
}
