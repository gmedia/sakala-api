<?php

declare(strict_types=1);

namespace App\Data\Learn;

use App\Enums\LearnSurveyQuestionTrend;
use App\Enums\LearnSurveyReuse;

/** A teacher's answers to the end-of-class survey (ADR-026, design section 13). */
final readonly class ClassroomSurveyAnswerData
{
    public function __construct(
        public LearnSurveyReuse $reuse,
        public LearnSurveyQuestionTrend $questionTrend,
        /** Trimmed; null when left empty. */
        public ?string $suggestion,
    ) {}
}
