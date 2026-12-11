<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\ClassroomNotice;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\User;
use App\Notifications\Classroom\ClassroomLifecycleNotification;
use App\Services\Learn\ClassroomNoticeSender;
use App\Services\Learn\ClassSeatSleeper;
use App\Support\Learn\ClassroomAudit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * A teacher removes a participant (ADR-026, design section 8): for that
 * seat alone, as if the class had ended. The enrollment becomes `removed`,
 * the seat's running projects sleep, deploys and new projects there are
 * refused (CLASSROOM_PARTICIPANT_REMOVED), the participant can still wake
 * and move projects to their personal workspace, and classrooms:sweep
 * deletes the seat ClassroomRules::REMOVED_SEAT_RETENTION_DAYS later, or at
 * the class's purge if that comes first. Staff stay viewers until then. The
 * participant is told, after commit; the place in the class is free at once.
 *
 * Locks: the class row, then the enrollment row, then the seat's projects
 * (users, workspaces, classrooms, limit_profiles, projects; enrollment rows
 * after classrooms). A submission waits on the enrollment row, so it lands
 * before the removal or is refused after it.
 */
final class RemoveClassroomParticipantAction
{
    public function __construct(
        private readonly ClassSeatSleeper $sleeper,
        private readonly ClassroomNoticeSender $notices,
    ) {}

    /** @throws ModelNotFoundException when the row is not an active participant of the class (any more) */
    public function handle(User $actor, Classroom $classroom, ClassroomEnrollment $enrollment): ClassroomEnrollment
    {
        return DB::transaction(function () use ($actor, $classroom, $enrollment): ClassroomEnrollment {
            /** @var Classroom $lockedClassroom */
            $lockedClassroom = Classroom::query()->whereKey($classroom->id)->lockForUpdate()->firstOrFail();

            /** @var ClassroomEnrollment $locked */
            $locked = ClassroomEnrollment::query()
                ->whereKey($enrollment->id)
                ->where('classroom_id', $lockedClassroom->id)
                ->where('status', ClassroomEnrollmentStatus::Active)
                ->whereNotNull('seat_workspace_id')
                ->lockForUpdate()
                ->firstOrFail();

            $locked->update([
                'status' => ClassroomEnrollmentStatus::Removed,
                'removed_at' => CarbonImmutable::now(),
            ]);
            $locked->setRelation('classroom', $lockedClassroom);

            /** @var string $seatId */
            $seatId = $locked->seat_workspace_id;
            $slept = $this->sleeper->sleep([$seatId], ClassSeatSleeper::REASON_PARTICIPANT_REMOVED, $locked->id);
            $deletesAt = $locked->seatDeletesAt();

            ClassroomAudit::record($actor, 'classroom.participant_removed', $lockedClassroom, [
                'enrollment_id' => $locked->id,
                'seat_workspace_id' => $seatId,
                'seat_deletes_at' => $deletesAt?->toAtomString(),
                'sleep_commands' => $slept,
            ]);

            if ($deletesAt !== null) {
                $this->notices->send($locked->user, $seatId, new ClassroomLifecycleNotification(
                    notice: ClassroomNotice::Removed,
                    classroomId: $lockedClassroom->id,
                    classroomName: $lockedClassroom->name,
                    deletesAt: $deletesAt,
                ));
            }

            return $locked;
        });
    }
}
