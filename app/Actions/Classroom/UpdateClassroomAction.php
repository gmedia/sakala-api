<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Data\Classroom\ClassroomSettingsData;
use App\Enums\ClassroomStatus;
use App\Exceptions\Classroom\ClassroomEndedByAdminException;
use App\Exceptions\Classroom\ClassroomPurgedException;
use App\Exceptions\Classroom\ClassroomPurgeStartedException;
use App\Models\Classroom;
use App\Models\User;
use App\Services\Learn\ClassroomRules;
use App\Support\Learn\ClassroomAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Changes a class's name, end date, archive days, or whether it asks for a
 * student number, under the class row lock that joining takes, so a join
 * sees the settings before or after the change, never half of it. The audit
 * keeps the names of the fields that changed, not their values.
 *
 * The end of a class follows its dates (ADR-026, slice A5):
 *
 * - a new `ends_at` (always in the future) on an `archived` class brings it
 *   back to `active`: `archived_at`, `purge_at`, and the purge reminders are
 *   cleared, and the sweep archives it again at the new end. Its projects
 *   stay asleep until someone wakes or deploys them; the class link has to
 *   be made again;
 * - a new `ends_at` clears `end_reminded_at`, so participants are reminded
 *   of the new date (at once when it is within the reminder window);
 * - new `archive_days` on an `archived` class moves `purge_at`, which must
 *   stay in the future, and a purge reminder whose threshold now lies ahead
 *   is sent again;
 * - past `purge_at` the dates are final (CLASSROOM_PURGE_STARTED): the
 *   sweep may already have deleted seats;
 * - a `purged` class changes no more (CLASSROOM_PURGED);
 * - a class an admin ended (`ended_by_admin_at`) keeps its `ends_at`: a
 *   teacher moving it would open the class again behind the admin's back,
 *   so the whole request is refused with CLASSROOM_ENDED_BY_ADMIN.
 */
final class UpdateClassroomAction
{
    /**
     * @throws ClassroomEndedByAdminException
     * @throws ClassroomPurgedException
     * @throws ClassroomPurgeStartedException
     * @throws ValidationException when new archive days put `purge_at` in the past
     */
    public function handle(User $actor, Classroom $classroom, ClassroomSettingsData $settings): Classroom
    {
        return DB::transaction(function () use ($actor, $classroom, $settings): Classroom {
            /** @var Classroom $locked */
            $locked = Classroom::query()->whereKey($classroom->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === ClassroomStatus::Purged) {
                throw new ClassroomPurgedException;
            }

            $now = CarbonImmutable::now();
            $locked->fill($settings->attributes());
            $reopened = false;

            // An admin's end holds until an admin opens the class again
            // (ADR-026, slice A6): refused before anything is decided.
            if ($locked->ended_by_admin_at !== null && $locked->isDirty('ends_at')) {
                throw new ClassroomEndedByAdminException;
            }

            // Past purge_at the sweep is deleting the seats (possibly some
            // already gone, or held up by a node): the dates are final.
            if ($locked->status === ClassroomStatus::Archived
                && $locked->purge_at?->lessThanOrEqualTo($now) === true
                && $locked->isDirty(['ends_at', 'archive_days'])) {
                throw new ClassroomPurgeStartedException;
            }

            if ($locked->isDirty('ends_at') && $locked->status === ClassroomStatus::Archived) {
                $locked->forceFill([
                    'status' => ClassroomStatus::Active,
                    'archived_at' => null,
                    'purge_at' => null,
                    'purge_reminded_14_days_at' => null,
                    'purge_reminded_3_days_at' => null,
                ]);
                $reopened = true;
            }

            // A new end date is a new reminder: the sweep tells participants
            // the new date once it is within the reminder window, also when
            // it already is.
            if ($locked->isDirty('ends_at')) {
                $locked->end_reminded_at = null;
            }

            if (! $reopened && $locked->status === ClassroomStatus::Archived && $locked->isDirty('archive_days')) {
                $this->movePurge($locked, $now);
            }

            $changed = array_values(array_intersect(array_keys($locked->getDirty()), array_keys($settings->attributes())));

            if ($locked->isDirty()) {
                $locked->save();
            }

            if ($changed !== []) {
                ClassroomAudit::record($actor, 'classroom.updated', $locked, ['fields' => $changed]);
            }

            if ($reopened) {
                ClassroomAudit::record($actor, 'classroom.reopened', $locked, ['ends_at' => $locked->ends_at->toAtomString()]);
            }

            return $locked;
        });
    }

    /**
     * `purge_at` follows `archive_days` from the class's end. It must stay in
     * the future: a past date would delete participant data on the next sweep
     * without the reminders the participants were promised.
     */
    private function movePurge(Classroom $classroom, CarbonImmutable $now): void
    {
        $purgeAt = $classroom->ends_at->addDays($classroom->archive_days);

        if ($purgeAt->lessThanOrEqualTo($now)) {
            throw ValidationException::withMessages([
                'archive_days' => ['Masa arsip sependek ini sudah lewat untuk kelas yang selesai pada tanggal itu. Pilih masa arsip yang lebih panjang.'],
            ]);
        }

        $classroom->purge_at = $purgeAt;

        if ($purgeAt->greaterThan($now->addDays(ClassroomRules::PURGE_FIRST_REMINDER_DAYS))) {
            $classroom->purge_reminded_14_days_at = null;
        }

        if ($purgeAt->greaterThan($now->addDays(ClassroomRules::PURGE_LAST_REMINDER_DAYS))) {
            $classroom->purge_reminded_3_days_at = null;
        }
    }
}
