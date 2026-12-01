<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/** The class has ended: no one joins and no link is made. */
final class ClassroomArchivedException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_ARCHIVED';

    public const STATUS = 409;

    public const DESCRIPTION = 'The class is no longer `active`, or its `ends_at` has passed: joining, making a class link, adding, changing, or reordering assignments, linking a project, and submitting are refused.';

    public function __construct()
    {
        parent::__construct('Kelas ini sudah selesai.');
    }
}
