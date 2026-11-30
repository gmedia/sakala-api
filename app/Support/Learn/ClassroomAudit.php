<?php

declare(strict_types=1);

namespace App\Support\Learn;

use App\Models\AuditEvent;
use App\Models\Classroom;
use App\Models\User;

/**
 * Class changes (ADR-026), recorded with IDs, roles, and field names only: no
 * email address, person's name, or student number lands in the audit trail.
 */
final class ClassroomAudit
{
    /** @param array<string, mixed> $metadata */
    public static function record(?User $actor, string $action, Classroom $classroom, array $metadata = []): void
    {
        AuditEvent::query()->create([
            'actor_type' => $actor !== null ? User::class : 'system',
            'actor_id' => $actor !== null ? (string) $actor->id : null,
            'action' => $action,
            'subject_type' => Classroom::class,
            'subject_id' => $classroom->id,
            'metadata' => ['host_workspace_id' => $classroom->host_workspace_id, ...$metadata],
        ]);
    }
}
