<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Enums\ClassroomStatus;
use App\Exceptions\Classroom\ClassroomNotEndedException;
use App\Exceptions\Classroom\ClassroomPurgedException;
use App\Exceptions\Classroom\ClassroomPurgeStartedException;
use App\Models\Classroom;
use App\Models\User;
use App\Services\Learn\ClassroomLifecycle;
use App\Support\Admin\AdminAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * An admin opens an ended class again (ADR-026, slice A6) with a new
 * `ends_at` in the future, and clears `ended_by_admin_at`, so its teachers
 * manage the end date again. The only way to undo EndClassroomByAdminAction.
 *
 * The new date follows the same rules as a teacher's PATCH
 * (ClassroomLifecycle::applyNewDates(), slice A5): an `archived` class comes
 * back to `active` with `archived_at`, `purge_at`, and the reminders cleared;
 * once `purge_at` has passed the dates are final (CLASSROOM_PURGE_STARTED),
 * and a `purged` class does not come back (CLASSROOM_PURGED). The class link
 * and invitations stay as they are; a teacher makes a new link when needed,
 * and the seats' projects stay asleep until someone wakes or deploys them.
 * Locks only the class row.
 */
final class ReopenClassroomByAdminAction
{
    public function __construct(
        private readonly ClassroomLifecycle $lifecycle,
    ) {}

    /**
     * @throws ClassroomNotEndedException
     * @throws ClassroomPurgedException
     * @throws ClassroomPurgeStartedException
     */
    public function handle(User $admin, Classroom $classroom, CarbonImmutable $endsAt, string $reason): Classroom
    {
        return DB::transaction(function () use ($admin, $classroom, $endsAt, $reason): Classroom {
            /** @var Classroom $locked */
            $locked = Classroom::query()->whereKey($classroom->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === ClassroomStatus::Purged) {
                throw new ClassroomPurgedException;
            }

            if (! $locked->hasEnded()) {
                throw new ClassroomNotEndedException;
            }

            $previous = $locked->ends_at;
            $wasEndedByAdmin = $locked->ended_by_admin_at !== null;
            $locked->fill(['ends_at' => $endsAt, 'ended_by_admin_at' => null]);
            $reopened = $this->lifecycle->applyNewDates($locked, CarbonImmutable::now());
            $locked->save();

            AdminAudit::record($admin, 'classroom.admin_reopened', $locked, $reason, [
                'host_workspace_id' => $locked->host_workspace_id,
                'previous_ends_at' => $previous->toAtomString(),
                'was_ended_by_admin' => $wasEndedByAdmin,
                'was_archived' => $reopened,
            ]);

            return $locked;
        });
    }
}
