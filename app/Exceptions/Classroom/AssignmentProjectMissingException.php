<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/** Submitting needs a project linked to the assignment. */
final class AssignmentProjectMissingException extends ClassroomRuleException
{
    public const CODE = 'ASSIGNMENT_PROJECT_MISSING';

    public const STATUS = 409;

    public const DESCRIPTION = 'No project is linked to the assignment, or the linked project was deleted. Link one first.';

    public function __construct()
    {
        parent::__construct('Tautkan proyek ke penugasan ini dulu sebelum mengumpulkan.');
    }
}
