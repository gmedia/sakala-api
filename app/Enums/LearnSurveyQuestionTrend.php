<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Teacher survey, question 2 (ADR-026, design section 13): technical questions from participants compared with
 * the teacher's previous class.
 */
enum LearnSurveyQuestionTrend: string
{
    /** "Lebih sedikit". */
    case Fewer = 'fewer';

    /** "Sama". */
    case Same = 'same';

    /** "Lebih banyak". */
    case More = 'more';
}
