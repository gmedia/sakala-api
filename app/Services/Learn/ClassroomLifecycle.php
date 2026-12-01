<?php

declare(strict_types=1);

namespace App\Services\Learn;

use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\ClassroomNotice;
use App\Enums\ClassroomStatus;
use App\Exceptions\Classroom\ClassroomPurgeStartedException;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\User;
use App\Notifications\Classroom\ClassroomLifecycleNotification;
use App\Support\Learn\ClassroomAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Ending a class (ADR-026, design section 8), shared by classrooms:sweep at
 * `ends_at` and by a teacher ending it early, so both do exactly the same:
 *
 * - status `archived`, `archived_at` now, `purge_at` = `ends_at` +
 *   `archive_days`; an early end moves `ends_at` to now first;
 * - the class link and invitations stop working: joining and accepting
 *   answer CLASSROOM_ARCHIVED (as they already did once `ends_at` passed),
 *   so the join page can say the class ended; the purge clears the link;
 * - the running projects of every seat (active and removed participants)
 *   sleep through ClassSeatSleeper, in the same transaction;
 * - each active participant is told, after commit.
 *
 * Under the class row lock (FOR UPDATE): a join, an import, or a staff
 * change waits for it and then sees the class ended. Projects are locked
 * after the class.
 *
 * Also the rules for new dates on an ended class (applyNewDates()), shared
 * by a teacher's PATCH and an admin opening the class again, so both bring a
 * class back the same way.
 */
final class ClassroomLifecycle
{
    public function __construct(
        private readonly ClassSeatSleeper $sleeper,
        private readonly ClassroomNoticeSender $notices,
    ) {}

    /**
     * @return Classroom|null The archived class, or null when it was no longer `active` or, for the sweep, its
     *                        `ends_at` had not passed (a teacher moved it meanwhile).
     */
    public function archive(string $classroomId, ?User $actor = null, bool $early = false): ?Classroom
    {
        return DB::transaction(function () use ($classroomId, $actor, $early): ?Classroom {
            /** @var Classroom|null $classroom */
            $classroom = Classroom::query()->whereKey($classroomId)->lockForUpdate()->first();
            $now = CarbonImmutable::now();

            if ($classroom === null || $classroom->status !== ClassroomStatus::Active) {
                return null;
            }

            if (! $early && $classroom->ends_at->greaterThan($now)) {
                return null;
            }

            $endsAt = $early && $classroom->ends_at->greaterThan($now) ? $now : $classroom->ends_at;

            $classroom->update([
                'status' => ClassroomStatus::Archived,
                'ends_at' => $endsAt,
                'archived_at' => $now,
                'purge_at' => $endsAt->addDays($classroom->archive_days),
            ]);

            $enrollments = ClassroomEnrollment::query()
                ->where('classroom_id', $classroom->id)
                ->whereIn('status', [ClassroomEnrollmentStatus::Active, ClassroomEnrollmentStatus::Removed])
                ->whereNotNull('seat_workspace_id')
                ->with('user')
                ->orderBy('id')
                ->get();

            /** @var list<string> $seatIds */
            $seatIds = $enrollments->pluck('seat_workspace_id')->all();
            $slept = $this->sleeper->sleep($seatIds, ClassSeatSleeper::REASON_CLASSROOM_ENDED, $classroom->id);

            ClassroomAudit::record($actor, 'classroom.archived', $classroom, [
                'early' => $early,
                'purge_at' => $classroom->purge_at?->toAtomString(),
                'sleep_commands' => $slept,
            ]);

            foreach ($enrollments as $enrollment) {
                if ($enrollment->status !== ClassroomEnrollmentStatus::Active) {
                    continue;
                }

                $enrollment->setRelation('classroom', $classroom);
                $deletesAt = $enrollment->seatDeletesAt();

                if ($deletesAt !== null) {
                    $this->notices->send($enrollment->user, $enrollment->seat_workspace_id, new ClassroomLifecycleNotification(
                        notice: ClassroomNotice::Ended,
                        classroomId: $classroom->id,
                        classroomName: $classroom->name,
                        deletesAt: $deletesAt,
                    ));
                }
            }

            return $classroom;
        });
    }

    /**
     * A new `ends_at` or `archive_days` the caller filled into a class it
     * locked FOR UPDATE (a teacher's PATCH, an admin opening the class again).
     * Fills, the caller saves:
     *
     * - past `purge_at` the dates are final (CLASSROOM_PURGE_STARTED): the
     *   sweep may already have deleted seats, and a class brought back now
     *   would run without them;
     * - a new `ends_at` on an `archived` class brings it back to `active`:
     *   `archived_at`, `purge_at`, and the purge reminders are cleared, and
     *   the sweep archives it again at the new end. Its projects stay asleep
     *   until someone wakes or deploys them;
     * - a new `ends_at` clears `end_reminded_at`, so participants are told
     *   the new date once.
     *
     * A `purged` class is the caller's to refuse (CLASSROOM_PURGED) before it
     * fills anything.
     *
     * @return bool Whether an `archived` class came back to `active`.
     *
     * @throws ClassroomPurgeStartedException
     */
    public function applyNewDates(Classroom $locked, CarbonImmutable $now): bool
    {
        if (! $locked->isDirty(['ends_at', 'archive_days'])) {
            return false;
        }

        if ($locked->status === ClassroomStatus::Archived && $locked->purge_at?->lessThanOrEqualTo($now) === true) {
            throw new ClassroomPurgeStartedException;
        }

        if (! $locked->isDirty('ends_at')) {
            return false;
        }

        $locked->end_reminded_at = null;

        if ($locked->status !== ClassroomStatus::Archived) {
            return false;
        }

        $locked->forceFill([
            'status' => ClassroomStatus::Active,
            'archived_at' => null,
            'purge_at' => null,
            'purge_reminded_14_days_at' => null,
            'purge_reminded_3_days_at' => null,
        ]);

        return true;
    }
}
