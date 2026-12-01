<?php

declare(strict_types=1);

namespace App\Services\Learn;

use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\ClassroomNotice;
use App\Enums\ClassroomStatus;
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
}
