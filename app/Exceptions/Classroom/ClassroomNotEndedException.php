<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/** Opening a class again needs a class that has ended (ADR-026, slice A6). */
final class ClassroomNotEndedException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_NOT_ENDED';

    public const STATUS = 409;

    public const DESCRIPTION = 'The class is still running (`active` and before `ends_at`), so there is nothing to open again. Nothing changed.';

    public function __construct()
    {
        parent::__construct('Kelas ini masih berjalan.');
    }
}
