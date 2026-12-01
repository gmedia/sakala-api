<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/** Only someone who taught the class before it ended answers its survey (ADR-026, design section 13). */
final class ClassroomSurveyNotEligibleException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_SURVEY_NOT_ELIGIBLE';

    public const STATUS = 409;

    public const DESCRIPTION = 'The caller is a teacher of the class but became one after its `ends_at` (for example appointed by an admin after the class ended), so they did not teach it. Nothing is stored.';

    public function __construct()
    {
        parent::__construct('Survei ini untuk pengajar yang mengajar kelas sebelum kelas selesai.');
    }
}
