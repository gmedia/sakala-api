<?php

declare(strict_types=1);

namespace App\Services\Learn;

use App\Enums\ClassroomEnrollmentStatus;
use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Exceptions\Classroom\ClassroomParticipantRemovedException;
use App\Models\ClassroomEnrollment;
use App\Models\Workspace;

/**
 * Whether a class seat still takes new work (ADR-026, slice A5): once its
 * class has ended, or a teacher removed its participant, deploying and
 * creating projects there are refused. Waking, reading, and moving a project
 * out are not asked here and keep working until the seat is deleted.
 *
 * Applies whether or not SAKALA_LEARN_ENABLED is on, like the class limits
 * (design section 20, A4 item 8): a seat left behind by a switched-off
 * feature must not become extra quota.
 *
 * The class is read without a lock. "Ended" also means `ends_at` has passed,
 * so the hourly sweep does not open a window; only a teacher ending the
 * class early can race a deployment already past this check, which then
 * runs and falls asleep with the idle sweep (docs/LEARN.md).
 */
final class ClassSeatGate
{
    /**
     * @throws ClassroomArchivedException when the seat's class has ended
     * @throws ClassroomParticipantRemovedException when a teacher removed the seat's participant
     */
    public function ensureOpen(?Workspace $workspace): void
    {
        if ($workspace === null || ! $workspace->isClassSeat()) {
            return;
        }

        $enrollment = ClassroomEnrollment::query()
            ->where('seat_workspace_id', $workspace->id)
            ->with('classroom')
            ->first();

        // A seat always has its enrollment until both are deleted together.
        if ($enrollment === null || $enrollment->classroom === null) {
            throw new ClassroomArchivedException;
        }

        if ($enrollment->status === ClassroomEnrollmentStatus::Removed) {
            throw ClassroomParticipantRemovedException::forSeat();
        }

        if ($enrollment->classroom->hasEnded()) {
            throw new ClassroomArchivedException;
        }
    }
}
