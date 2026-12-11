<?php

declare(strict_types=1);

namespace App\Services\Runtime;

use App\Models\Classroom;
use App\Models\Workspace;
use App\Services\Learn\ClassroomCapacity;
use App\Support\Database\RowLock;

/**
 * The locks a path takes before it starts containers of a project
 * (deploying, waking, unsuspending), so the running container limits of the
 * workspace and, for a class seat, of its class (ADR-026) are counted one
 * request at a time: the workspace row, then the class row of a seat. The
 * caller locks the project row next.
 *
 * Lock order: users, workspaces, classrooms, limit_profiles, projects. Both
 * rows are taken FOR NO KEY UPDATE. Every writer that counts workspace quotas
 * still waits for it (they take FOR UPDATE or the same), but a row that only
 * references the workspace does not: adding class staff holds the class and
 * inserts `viewer` rows into every seat, whose foreign keys take
 * FOR KEY SHARE on the seat, and must not wait on a deployment that waits on
 * the class.
 */
final class ContainerSlotLock
{
    public function __construct(
        private readonly ClassroomCapacity $classrooms,
    ) {}

    /**
     * Locks the workspace and a seat's class for the caller's transaction.
     * Returns the class, with its host and the host's profile loaded, for
     * PilotRuntimeLimitService to count against without looking it up again;
     * null for any other workspace, or for a project without a workspace.
     */
    public function lock(?string $workspaceId): ?Classroom
    {
        if ($workspaceId === null) {
            return null;
        }

        /** @var Workspace|null $workspace */
        $workspace = Workspace::query()->whereKey($workspaceId)->lock(RowLock::NO_KEY_UPDATE)->first();

        return $this->classrooms->lockClassroomOfSeat($workspace);
    }
}
