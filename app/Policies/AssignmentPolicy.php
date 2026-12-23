<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Assignment;
use App\Models\User;

/**
 * Assignments (ADR-026, slice A3), decided through their class: teachers
 * manage them; teachers and mentors read them, every participant's progress,
 * and ask for checks again; an active participant of the class reads them
 * and works on their own submission. Everyone else, the host's owners who
 * are not staff included, gets the generic 403.
 */
final class AssignmentPolicy
{
    public function __construct(private readonly ClassroomPolicy $classrooms) {}

    /**
     * No scope of a personal access token covers Sakala Learn: a request made
     * with one is refused everything here.
     */
    public function before(User $user, string $ability): ?bool
    {
        return $user->actsThroughAccessToken() ? false : null;
    }

    public function view(User $user, Assignment $assignment): bool
    {
        $classroom = $assignment->classroom;

        return $classroom !== null
            // Participants first: the host's two-factor requirement stops its staff, never a participant.
            && ($this->classrooms->participate($user, $classroom) || $this->classrooms->view($user, $classroom));
    }

    public function update(User $user, Assignment $assignment): bool
    {
        return $assignment->classroom !== null && $this->classrooms->update($user, $assignment->classroom);
    }

    /** Every participant's progress, their checks, and "Periksa ulang". */
    public function viewProgress(User $user, Assignment $assignment): bool
    {
        return $assignment->classroom !== null && $this->classrooms->view($user, $assignment->classroom);
    }

    /** The caller's own submission: link a project, submit, read its checks. */
    public function submit(User $user, Assignment $assignment): bool
    {
        return $assignment->classroom !== null && $this->classrooms->participate($user, $assignment->classroom);
    }
}
