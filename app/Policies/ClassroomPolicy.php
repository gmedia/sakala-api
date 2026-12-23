<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\User;
use App\Models\Workspace;

/**
 * Classes (ADR-026). Owners and members of a team create classes on it; any
 * member lists them. Inside a class only its staff read it, and only its
 * teachers change it, both while they still belong to the host: being an
 * owner of the host is not enough to see a class's participants. Everyone
 * else gets the generic 403. No admin bypass: admin management of classes
 * belongs to the admin API.
 */
final class ClassroomPolicy
{
    /**
     * No scope of a personal access token covers Sakala Learn: a request made
     * with one is refused everything here.
     */
    public function before(User $user, string $ability): ?bool
    {
        return $user->actsThroughAccessToken() ? false : null;
    }

    public function viewAny(User $user, Workspace $host): bool
    {
        return $host->authorizedRoleOf($user) !== null;
    }

    public function create(User $user, Workspace $host): bool
    {
        return $host->authorizedRoleOf($user)?->managesProjects() === true;
    }

    public function view(User $user, Classroom $classroom): bool
    {
        return $classroom->staffRoleOf($user) !== null
            && $classroom->host?->authorizedRoleOf($user) !== null;
    }

    /** Settings and the class link. */
    public function update(User $user, Classroom $classroom): bool
    {
        return $classroom->staffRoleOf($user)?->managesClassroom() === true
            && $classroom->host?->authorizedRoleOf($user)?->managesProjects() === true;
    }

    /**
     * An active participant with a class seat: reads the class's assignments,
     * links a project from their own seat, and submits (ADR-026, slice A3).
     */
    public function participate(User $user, Classroom $classroom): bool
    {
        return ClassroomEnrollment::activeOf($user, $classroom->id) !== null;
    }
}
