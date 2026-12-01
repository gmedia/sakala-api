<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/**
 * The class has ended: no one joins, no link is made, and its class seats
 * take no new deployment or project (slice A5).
 */
final class ClassroomArchivedException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_ARCHIVED';

    public const STATUS = 409;

    public const DESCRIPTION = 'The class is no longer `active`, or its `ends_at` has passed: joining, making a class link, adding, changing, or reordering assignments, linking a project, and submitting are refused; so are deploying and creating projects in its class seats, and ending a class that has already ended. Waking, reading, and moving a project to the personal workspace still work.';

    public function __construct()
    {
        parent::__construct('Kelas ini sudah selesai.');
    }
}
