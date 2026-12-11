<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Classroom;

use App\Data\Learn\ClassroomSurveyData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The end-of-class survey of one class for the calling teacher (ADR-026, design section 13): whether it is open,
 * and their own answer. Every field is always present; the answer fields are null until the teacher answers.
 *
 * @property ClassroomSurveyData $resource
 */
final class ClassroomSurveyResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $classroom = $this->resource->classroom;
        $answer = $this->resource->answer;

        return [
            'classroom_id' => $classroom->id,
            /** The class's `ends_at`: the survey opens then, or earlier when the class is ended early. */
            'opens_at' => $classroom->ends_at->toAtomString(),
            /** True once the class has ended; `PUT` answers `409 CLASSROOM_SURVEY_NOT_OPEN` before that. */
            'is_open' => $classroom->hasEnded(),
            /**
             * True when the caller was a teacher of the class at its `ends_at`. A teacher appointed later did not
             * teach it: `PUT` answers `409 CLASSROOM_SURVEY_NOT_ELIGIBLE`, and Console does not offer the survey.
             */
            'eligible' => $this->resource->eligible,
            /** True once the caller has answered; answering again changes the same answer. */
            'answered' => $answer !== null,
            /** Would use Sakala Learn again next semester; null before answering. */
            'reuse' => $answer?->survey_reuse,
            /** Technical questions compared with the previous class; null before answering. */
            'technical_questions' => $answer?->survey_question_trend,
            /** Free text, shown as text; null when left empty or before answering. */
            'suggestion' => $answer === null || $answer->message === '' ? null : $answer->message,
            /** When the caller first answered; null before answering. */
            'answered_at' => $answer?->created_at?->toAtomString(),
            /** When the caller last changed the answer; null before answering. */
            'updated_at' => $answer?->updated_at?->toAtomString(),
        ];
    }
}
