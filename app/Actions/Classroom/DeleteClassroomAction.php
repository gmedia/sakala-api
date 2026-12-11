<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Actions\Workspace\WorkspaceOwnership;
use App\Enums\ClassroomEnrollmentStatus;
use App\Exceptions\Classroom\ClassroomNotEmptyException;
use App\Exceptions\Classroom\ClassroomRemovedSeatsPendingException;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\User;
use App\Services\Learn\ClassroomRules;
use App\Services\Learn\ClassSeatEraser;
use App\Services\Workspace\WorkspaceContentEraser;
use App\Support\Learn\ClassroomAudit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a class nobody takes part in (ADR-026), with its staff and its
 * ended enrollments, so its team can be deleted afterwards. A class with
 * active participants is refused: their seats go with the end-of-class
 * cycle, never from under them.
 *
 * Removed participants still own their class seat until `seat_deletes_at`
 * (14 days after removal), and the class row is what leads the sweep to
 * it, so a seat must never outlive its class (staging, 11 December 2026:
 * the seat stayed, and its owner could neither delete nor leave it). A
 * removed seat that is already empty is deleted first, the way the sweep
 * deletes it (ClassSeatEraser). One that still holds a project or a managed
 * resource keeps the date its owner was told, so the class is refused with
 * CLASSROOM_REMOVED_SEATS_PENDING until the sweep, or its owner moving
 * everything out, empties it. While SAKALA_CLASSROOM_PURGE_PAUSED is on no
 * seat is deleted here either, so every removed seat holds the class.
 *
 * Lock order: the empty seats are erased before any lock here (each seat,
 * then its enrollment, in ClassSeatEraser), then the host and the class,
 * the order joining and leaving the team keep.
 */
final class DeleteClassroomAction
{
    public function __construct(
        private readonly ClassSeatEraser $seats,
        private readonly WorkspaceContentEraser $content,
    ) {}

    /**
     * @throws ClassroomNotEmptyException
     * @throws ClassroomRemovedSeatsPendingException
     */
    public function handle(User $actor, Classroom $classroom): void
    {
        // Read without a lock first, so a class that is refused loses nothing.
        $this->refuseActiveParticipants($classroom->id);
        $this->eraseEmptyRemovedSeats($actor, $classroom->id);

        DB::transaction(function () use ($actor, $classroom): void {
            WorkspaceOwnership::lock($classroom->host()->firstOrFail());

            /** @var Classroom $locked */
            $locked = Classroom::query()->whereKey($classroom->id)->lockForUpdate()->firstOrFail();

            $this->refuseActiveParticipants($locked->id);

            $pending = $this->removedSeats($locked->id);

            if ($pending->isNotEmpty()) {
                $latest = $pending
                    ->map(fn (ClassroomEnrollment $enrollment): ?CarbonImmutable => $enrollment->seatDeletesAt())
                    ->filter()
                    ->max();

                throw new ClassroomRemovedSeatsPendingException($pending->count(), $latest?->toAtomString());
            }

            ClassroomAudit::record($actor, 'classroom.deleted', $locked);

            $locked->delete();
        });
    }

    /** @throws ClassroomNotEmptyException */
    private function refuseActiveParticipants(string $classroomId): void
    {
        $participants = ClassroomEnrollment::query()
            ->where('classroom_id', $classroomId)
            ->whereIn('status', ClassroomEnrollmentStatus::heldValues())
            ->count();

        if ($participants > 0) {
            throw new ClassroomNotEmptyException($participants);
        }
    }

    /**
     * A removed seat cannot gain a project or a resource (409
     * CLASSROOM_PARTICIPANT_REMOVED), so one read empty stays empty; the
     * eraser checks again under the seat lock.
     */
    private function eraseEmptyRemovedSeats(User $actor, string $classroomId): void
    {
        // The emergency switch stops every seat deletion, this one too:
        // the class then waits like one whose seats still hold something.
        if (ClassroomRules::purgePaused()) {
            return;
        }

        foreach ($this->removedSeats($classroomId) as $enrollment) {
            if (! $this->content->holdsContent([(string) $enrollment->seat_workspace_id])) {
                $this->seats->erase($enrollment, ClassSeatEraser::REASON_CLASSROOM_DELETED, $actor);
            }
        }
    }

    /**
     * Removed participants whose seat is still there.
     *
     * @return Collection<int, ClassroomEnrollment>
     */
    private function removedSeats(string $classroomId): Collection
    {
        return ClassroomEnrollment::query()
            ->with('classroom')
            ->where('classroom_id', $classroomId)
            ->where('status', ClassroomEnrollmentStatus::Removed)
            ->whereNotNull('seat_workspace_id')
            ->orderBy('id')
            ->get();
    }
}
