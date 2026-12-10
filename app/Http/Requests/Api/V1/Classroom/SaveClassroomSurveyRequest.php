<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Classroom;

use App\Data\Learn\ClassroomSurveyAnswerData;
use App\Enums\LearnSurveyQuestionTrend;
use App\Enums\LearnSurveyReuse;
use App\Models\Classroom;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The teacher survey at the end of a class (ADR-026, design section 13). Teachers of the class only. */
final class SaveClassroomSurveyRequest extends FormRequest
{
    public const SUGGESTION_MAX_LENGTH = 2000;

    public function authorize(): bool
    {
        $classroom = $this->route('classroom');

        return $classroom instanceof Classroom && $this->user()?->can('update', $classroom) === true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Would you use Sakala Learn again next semester? */
            'reuse' => ['required', 'string', Rule::enum(LearnSurveyReuse::class)],
            /** Technical questions from participants compared with your previous class. */
            'technical_questions' => ['required', 'string', Rule::enum(LearnSurveyQuestionTrend::class)],
            /** Free text, shown as text. Empty or null when there is nothing to add. */
            'suggestion' => ['nullable', 'string', 'max:'.self::SUGGESTION_MAX_LENGTH],
        ];
    }

    public function toData(): ClassroomSurveyAnswerData
    {
        $suggestion = trim($this->string('suggestion')->toString());

        return new ClassroomSurveyAnswerData(
            reuse: LearnSurveyReuse::from($this->string('reuse')->toString()),
            questionTrend: LearnSurveyQuestionTrend::from($this->string('technical_questions')->toString()),
            suggestion: $suggestion === '' ? null : $suggestion,
        );
    }
}
