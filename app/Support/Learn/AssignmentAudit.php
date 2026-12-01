<?php

declare(strict_types=1);

namespace App\Support\Learn;

use App\Models\Assignment;
use App\Models\User;

/**
 * Assignment changes (ADR-026, slice A3), on the class's audit trail with
 * the assignment's ID. Like ClassroomAudit: IDs, flags, and field names
 * only, never a title, description, name, or student number.
 */
final class AssignmentAudit
{
    /** @param array<string, mixed> $metadata */
    public static function record(?User $actor, string $action, Assignment $assignment, array $metadata = []): void
    {
        $classroom = $assignment->classroom()->firstOrFail();

        ClassroomAudit::record($actor, $action, $classroom, ['assignment_id' => $assignment->id, ...$metadata]);
    }
}
