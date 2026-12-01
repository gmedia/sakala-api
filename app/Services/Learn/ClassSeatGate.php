<?php

declare(strict_types=1);

namespace App\Services\Learn;

use App\Enums\ClassroomEnrollmentStatus;
use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Exceptions\Classroom\ClassroomParticipantRemovedException;
use App\Models\Classroom;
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
 * A deployment passes the class ContainerSlotLock has locked (FOR NO KEY
 * UPDATE, which conflicts with the FOR UPDATE that ending a class takes), so
 * a teacher ending the class and a deployment are decided one after the
 * other: a deployment that waited for the end sees the class ended, and one
 * that came first was accepted before the end, runs, and falls asleep with
 * the idle sweep (docs/LEARN.md).
 * Other callers (creating a project, a database, a bucket, a Valkey store)
 * hold the seat's workspace row only, and read the class here without a
 * lock; "ended" also means `ends_at` has passed, so the hourly sweep opens no
 * window for them.
 */
final class ClassSeatGate
{
    /**
     * @param  Classroom|null  $lockedClassroom  The seat's class as the caller locked it in this transaction
     *                                           (ContainerSlotLock), used instead of reading it again.
     *
     * @throws ClassroomArchivedException when the seat's class has ended
     * @throws ClassroomParticipantRemovedException when a teacher removed the seat's participant
     */
    public function ensureOpen(?Workspace $workspace, ?Classroom $lockedClassroom = null): void
    {
        if ($workspace === null || ! $workspace->isClassSeat()) {
            return;
        }

        $enrollment = ClassroomEnrollment::query()
            ->where('seat_workspace_id', $workspace->id)
            ->first();

        // A seat always has its enrollment until both are deleted together.
        if ($enrollment === null) {
            throw new ClassroomArchivedException;
        }

        $classroom = $lockedClassroom?->id === $enrollment->classroom_id
            ? $lockedClassroom
            : $enrollment->classroom;

        if ($classroom === null) {
            throw new ClassroomArchivedException;
        }

        if ($enrollment->status === ClassroomEnrollmentStatus::Removed) {
            throw ClassroomParticipantRemovedException::forSeat();
        }

        if ($classroom->hasEnded()) {
            throw new ClassroomArchivedException;
        }
    }
}
