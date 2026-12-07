<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/** The due date has passed and the assignment takes no late submissions. */
final class AssignmentPastDueException extends ClassroomRuleException
{
    public const CODE = 'ASSIGNMENT_PAST_DUE';

    public const STATUS = 409;

    public const CONTEXT = ['due_at' => 'string'];

    public const DESCRIPTION = 'The assignment\'s `due_at` (ISO 8601) has passed and its `allows_late` is false. Decided by the time the request arrives. A submission made before stays as it was.';

    public function __construct(public readonly string $dueAt)
    {
        parent::__construct('Tenggat penugasan ini sudah lewat dan pengajar tidak menerima pengumpulan terlambat.');
    }

    /** @return array{due_at: string} */
    public function context(): array
    {
        return ['due_at' => $this->dueAt];
    }
}
