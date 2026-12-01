<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Actions\Assignment\TakeAssignmentSnapshotsAction;
use App\Data\Classroom\ClassroomSweepData;
use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\ClassroomNotice;
use App\Enums\ClassroomStatus;
use App\Models\Assignment;
use App\Models\AssignmentSubmission;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\Project;
use App\Notifications\Classroom\ClassroomLifecycleNotification;
use App\Services\Learn\ClassroomLifecycle;
use App\Services\Learn\ClassroomNoticeSender;
use App\Services\Learn\ClassroomRules;
use App\Services\Learn\ClassSeatEraser;
use App\Support\Learn\ClassroomAudit;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The end of classes (ADR-026, design section 8, decision 10), safe to run
 * again at any time: every step re-reads its class under the row lock and
 * records what it did on the class (`end_reminded_at`, `archived_at`,
 * `purge_reminded_14_days_at`, `purge_reminded_3_days_at`, `purged_at`), so
 * a second run, or two at once, sends nothing twice. Hourly keeps every date
 * within an hour.
 *
 * 1. ClassroomRules::END_REMINDER_DAYS before `ends_at`: active participants
 *    are told when it ends, when their seat goes, and how to move projects.
 *    A class created closer to its end than that gets the reminder at once.
 * 2. At `ends_at`: ClassroomLifecycle::archive() (status `archived`, seat
 *    projects asleep, `purge_at` set, participants told).
 * 3. 14 and 3 days before `purge_at`: participants who still have projects in
 *    their seat are told; one past both thresholds gets one reminder.
 * 4. At `purge_at`: the deadline snapshots the snapshot sweep has not taken
 *    yet are taken first (TakeAssignmentSnapshotsAction skips a purged
 *    class, so a deadline counted after the purge would be lost); then
 *    every seat is deleted (ClassSeatEraser); then
 *    invitations are deleted, every enrollment loses what it held about a
 *    person, submissions and their checks are deleted, and the class
 *    becomes `purged`. The class row, its assignments, and the enrollment
 *    rows (for counts) stay. A seat whose resources a node has not dropped
 *    yet keeps the class `archived` until a later run.
 * 5. Seats of participants removed ClassroomRules::REMOVED_SEAT_RETENTION_DAYS
 *    ago are deleted the same way.
 *
 * SAKALA_CLASSROOM_PURGE_PAUSED (emergency switch) skips steps 4 and 5
 * and logs a warning on every run; steps 1 to 3 still run.
 *
 * Runs whether or not SAKALA_LEARN_ENABLED is on (docs/LEARN.md): switching
 * the feature off must not keep participant data past the retention the
 * participants were told, nor delete it without the reminders, and the
 * project move a participant needs stays open while the feature is off.
 * Each class and seat is its own transaction, and a failure is reported and
 * retried on the next run without stopping the others.
 */
final class SweepClassroomsAction
{
    public function __construct(
        private readonly ClassroomLifecycle $lifecycle,
        private readonly ClassSeatEraser $seats,
        private readonly ClassroomNoticeSender $notices,
        private readonly TakeAssignmentSnapshotsAction $snapshots,
    ) {}

    public function handle(): ClassroomSweepData
    {
        $sweep = new ClassroomSweepData;
        $now = CarbonImmutable::now();

        $this->each(
            Classroom::query()
                ->where('status', ClassroomStatus::Active)
                ->whereNull('end_reminded_at')
                ->where('ends_at', '>', $now)
                ->where('ends_at', '<=', $now->addDays(ClassroomRules::END_REMINDER_DAYS)),
            fn (Classroom $classroom) => $sweep->endReminded += $this->remindEnd($classroom->id, $now) ? 1 : 0,
            $sweep,
        );

        $this->each(
            Classroom::query()
                ->where('status', ClassroomStatus::Active)
                ->where('ends_at', '<=', $now),
            fn (Classroom $classroom) => $sweep->archived += $this->lifecycle->archive($classroom->id) !== null ? 1 : 0,
            $sweep,
        );

        $this->each(
            Classroom::query()
                ->where('status', ClassroomStatus::Archived)
                ->where('purge_at', '>', $now)
                ->where('purge_at', '<=', $now->addDays(ClassroomRules::PURGE_FIRST_REMINDER_DAYS))
                ->where(fn (Builder $query) => $query->whereNull('purge_reminded_14_days_at')->orWhere(fn (Builder $query) => $query
                    ->whereNull('purge_reminded_3_days_at')
                    ->where('purge_at', '<=', $now->addDays(ClassroomRules::PURGE_LAST_REMINDER_DAYS)))),
            fn (Classroom $classroom) => $sweep->purgeReminded += $this->remindPurge($classroom->id, $now) ? 1 : 0,
            $sweep,
        );

        // The emergency switch stops every deletion of seats and data, and
        // says so on every run; reminders and the archive go on.
        if (ClassroomRules::purgePaused()) {
            $sweep->purgePaused = true;
            Log::warning('classrooms:sweep is not deleting class seats or participant data: SAKALA_CLASSROOM_PURGE_PAUSED is on, so data is kept past the retention participants were told.');

            return $sweep;
        }

        $this->each(
            Classroom::query()
                ->where('status', ClassroomStatus::Archived)
                ->where('purge_at', '<=', $now),
            fn (Classroom $classroom) => $sweep->purged += $this->purge($classroom, $now, $sweep) ? 1 : 0,
            $sweep,
        );

        $removed = ClassroomEnrollment::query()
            ->where('status', ClassroomEnrollmentStatus::Removed)
            ->whereNotNull('seat_workspace_id')
            ->where('removed_at', '<=', $now->subDays(ClassroomRules::REMOVED_SEAT_RETENTION_DAYS))
            ->orderBy('id')
            ->get();

        foreach ($removed as $enrollment) {
            $this->attempt(fn () => $sweep->seatsDeleted += $this->seats->erase($enrollment, ClassSeatEraser::REASON_PARTICIPANT_REMOVED) ? 1 : 0, $sweep);
        }

        return $sweep;
    }

    /**
     * @param  Builder<Classroom>  $query
     * @param  Closure(Classroom): mixed  $step
     */
    private function each(Builder $query, Closure $step, ClassroomSweepData $sweep): void
    {
        foreach ($query->orderBy('id')->get() as $classroom) {
            $this->attempt(fn () => $step($classroom), $sweep);
        }
    }

    /** One class or seat must not stop the others: report, count, and leave it for the next run. */
    private function attempt(Closure $step, ClassroomSweepData $sweep): void
    {
        try {
            $step();
        } catch (Throwable $exception) {
            report($exception);
            $sweep->failed++;
        }
    }

    private function remindEnd(string $classroomId, CarbonImmutable $now): bool
    {
        return DB::transaction(function () use ($classroomId, $now): bool {
            /** @var Classroom|null $classroom */
            $classroom = Classroom::query()->whereKey($classroomId)->lockForUpdate()->first();

            if ($classroom === null
                || $classroom->status !== ClassroomStatus::Active
                || $classroom->end_reminded_at !== null
                || $classroom->ends_at->lessThanOrEqualTo($now)
                || $classroom->ends_at->greaterThan($now->addDays(ClassroomRules::END_REMINDER_DAYS))) {
                return false;
            }

            $classroom->update(['end_reminded_at' => $now]);

            $participants = $this->activeParticipants($classroom);

            foreach ($participants as $enrollment) {
                $this->notices->send($enrollment->user, $enrollment->seat_workspace_id, new ClassroomLifecycleNotification(
                    notice: ClassroomNotice::EndingSoon,
                    classroomId: $classroom->id,
                    classroomName: $classroom->name,
                    deletesAt: $classroom->ends_at->addDays($classroom->archive_days),
                    endsAt: $classroom->ends_at,
                ));
            }

            ClassroomAudit::record(null, 'classroom.end_reminded', $classroom, [
                'days_before' => ClassroomRules::END_REMINDER_DAYS,
                'recipients' => $participants->count(),
            ]);

            return true;
        });
    }

    private function remindPurge(string $classroomId, CarbonImmutable $now): bool
    {
        return DB::transaction(function () use ($classroomId, $now): bool {
            /** @var Classroom|null $classroom */
            $classroom = Classroom::query()->whereKey($classroomId)->lockForUpdate()->first();

            if ($classroom === null || $classroom->status !== ClassroomStatus::Archived || $classroom->purge_at === null || $classroom->purge_at->lessThanOrEqualTo($now)) {
                return false;
            }

            $last = $classroom->purge_at->lessThanOrEqualTo($now->addDays(ClassroomRules::PURGE_LAST_REMINDER_DAYS));
            $first = $classroom->purge_at->lessThanOrEqualTo($now->addDays(ClassroomRules::PURGE_FIRST_REMINDER_DAYS));

            if ($last && $classroom->purge_reminded_3_days_at === null) {
                $classroom->update([
                    'purge_reminded_3_days_at' => $now,
                    'purge_reminded_14_days_at' => $classroom->purge_reminded_14_days_at ?? $now,
                ]);
                $days = ClassroomRules::PURGE_LAST_REMINDER_DAYS;
            } elseif ($first && $classroom->purge_reminded_14_days_at === null) {
                $classroom->update(['purge_reminded_14_days_at' => $now]);
                $days = ClassroomRules::PURGE_FIRST_REMINDER_DAYS;
            } else {
                return false;
            }

            // Only seats that still hold a project: an empty seat loses nothing.
            $recipients = ClassroomEnrollment::query()
                ->where('classroom_id', $classroom->id)
                ->whereIn('status', [ClassroomEnrollmentStatus::Active, ClassroomEnrollmentStatus::Removed])
                ->whereNotNull('seat_workspace_id')
                ->whereIn('seat_workspace_id', Project::query()->select('workspace_id')->whereNotNull('workspace_id'))
                ->with('user')
                ->orderBy('id')
                ->get();

            foreach ($recipients as $enrollment) {
                $enrollment->setRelation('classroom', $classroom);
                $deletesAt = $enrollment->seatDeletesAt();

                if ($deletesAt !== null) {
                    $this->notices->send($enrollment->user, $enrollment->seat_workspace_id, new ClassroomLifecycleNotification(
                        notice: ClassroomNotice::PurgeSoon,
                        classroomId: $classroom->id,
                        classroomName: $classroom->name,
                        deletesAt: $deletesAt,
                    ));
                }
            }

            ClassroomAudit::record(null, 'classroom.purge_reminded', $classroom, [
                'days_before' => $days,
                'recipients' => $recipients->count(),
            ]);

            return true;
        });
    }

    /** Every seat first, each on its own; the class only once none is left. */
    private function purge(Classroom $classroom, CarbonImmutable $now, ClassroomSweepData $sweep): bool
    {
        // Before anything is deleted, while every participant still has their
        // seat and submissions: a deadline that passed without its snapshot
        // (scheduler down, a deadline in the last minute) is counted now. A
        // class has at most AssignmentRules::MAX_PER_CLASSROOM assignments,
        // one current deadline each, fewer than one batch
        // (TakeAssignmentSnapshotsAction::BATCH_SIZE). A failure stops this purge
        // and is retried on the next run, so nothing is deleted uncounted.
        $this->snapshots->handle($classroom->id);

        $seated = ClassroomEnrollment::query()
            ->where('classroom_id', $classroom->id)
            ->whereNotNull('seat_workspace_id')
            ->orderBy('id')
            ->get();

        foreach ($seated as $enrollment) {
            $this->attempt(fn () => $sweep->seatsDeleted += $this->seats->erase($enrollment, ClassSeatEraser::REASON_CLASSROOM_PURGED) ? 1 : 0, $sweep);
        }

        return DB::transaction(function () use ($classroom, $now): bool {
            /** @var Classroom|null $locked */
            $locked = Classroom::query()->whereKey($classroom->id)->lockForUpdate()->first();

            if ($locked === null || $locked->status !== ClassroomStatus::Archived || $locked->purge_at === null || $locked->purge_at->greaterThan($now)) {
                return false;
            }

            // A seat left (a drop still on its way, an error): try again next run.
            if (ClassroomEnrollment::query()->where('classroom_id', $locked->id)->whereNotNull('seat_workspace_id')->exists()) {
                return false;
            }

            $invitations = ClassroomEnrollment::query()
                ->where('classroom_id', $locked->id)
                ->where('status', ClassroomEnrollmentStatus::Invited)
                ->delete();

            ClassroomEnrollment::query()
                ->where('classroom_id', $locked->id)
                ->where('status', ClassroomEnrollmentStatus::Active)
                ->update(['status' => ClassroomEnrollmentStatus::Ended]);

            $enrollments = ClassroomEnrollment::query()
                ->where('classroom_id', $locked->id)
                ->update(ClassSeatEraser::clearedAttributes());

            AssignmentSubmission::query()
                ->whereIn('assignment_id', Assignment::query()->select('id')->where('classroom_id', $locked->id))
                ->delete();

            $locked->update([
                'status' => ClassroomStatus::Purged,
                'purged_at' => $now,
                'join_token_hash' => null,
                'join_token_encrypted' => null,
                'join_expires_at' => null,
            ]);

            ClassroomAudit::record(null, 'classroom.purged', $locked, [
                'enrollments' => $enrollments,
                'invitations_deleted' => $invitations,
            ]);

            return true;
        });
    }

    /**
     * Active participants with their account, for a notice.
     *
     * @return Collection<int, ClassroomEnrollment>
     */
    private function activeParticipants(Classroom $classroom): Collection
    {
        return ClassroomEnrollment::query()
            ->where('classroom_id', $classroom->id)
            ->where('status', ClassroomEnrollmentStatus::Active)
            ->whereNotNull('seat_workspace_id')
            ->with('user')
            ->orderBy('id')
            ->get();
    }
}
