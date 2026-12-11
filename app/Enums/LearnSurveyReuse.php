<?php

declare(strict_types=1);

namespace App\Enums;

/** Teacher survey, question 1 (ADR-026, design section 13): would you use Sakala Learn again next semester? */
enum LearnSurveyReuse: string
{
    /** "Ya". */
    case Yes = 'yes';

    /** "Mungkin". */
    case Maybe = 'maybe';

    /** "Tidak". */
    case No = 'no';
}
