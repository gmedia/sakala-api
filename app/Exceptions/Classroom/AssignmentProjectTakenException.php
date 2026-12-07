<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/** A project is linked to one assignment at most. */
final class AssignmentProjectTakenException extends ClassroomRuleException
{
    public const CODE = 'ASSIGNMENT_PROJECT_TAKEN';

    public const STATUS = 409;

    public const CONTEXT = ['assignment_id' => 'string'];

    public const DESCRIPTION = 'The project is already linked to another assignment, `assignment_id`. Kept by a unique index on the project, so two links at once cannot both win.';

    public function __construct(public readonly string $assignmentId)
    {
        parent::__construct('Proyek ini sudah ditautkan ke penugasan lain. Satu proyek hanya untuk satu penugasan; buat proyek baru untuk penugasan ini.');
    }

    /** @return array{assignment_id: string} */
    public function context(): array
    {
        return ['assignment_id' => $this->assignmentId];
    }
}
