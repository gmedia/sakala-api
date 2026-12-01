<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Enums\ClassroomStatus;
use App\Models\Classroom;
use App\Models\User;
use App\Services\Learn\ClassroomLifecycle;
use App\Support\Admin\AdminAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * An admin ends a class now (ADR-026, slice A6), for example when its last
 * teacher cannot be reached, and sets `ended_by_admin_at`, so its teachers
 * cannot move `ends_at` to open it again (CLASSROOM_ENDED_BY_ADMIN); only
 * ReopenClassroomByAdminAction can.
 *
 * A class still `active` ends through the same path as a teacher ending it
 * (ClassroomLifecycle::archive(), slice A5): `ends_at` becomes now (or stays,
 * when it has already passed and the sweep has not archived the class yet),
 * the class is `archived` with `purge_at` counted from its end, the seats'
 * running projects sleep, and active participants are told. Its audit event
 * `classroom.archived` names the admin, next to `classroom.admin_ended` with
 * the reason.
 *
 * A class already `archived` or `purged` keeps its dates and only gets the
 * mark, so its teachers cannot reopen it either. A class an admin already
 * ended is left as it is, without an audit event, so a retried request
 * changes nothing. Locks the class row, then (when archiving) the seats'
 * running projects, the order of ending a class.
 */
final class EndClassroomByAdminAction
{
    public function __construct(
        private readonly ClassroomLifecycle $lifecycle,
    ) {}

    public function handle(User $admin, Classroom $classroom, string $reason): Classroom
    {
        return DB::transaction(function () use ($admin, $classroom, $reason): Classroom {
            /** @var Classroom $locked */
            $locked = Classroom::query()->whereKey($classroom->id)->lockForUpdate()->firstOrFail();

            if ($locked->ended_by_admin_at !== null) {
                return $locked;
            }

            $now = CarbonImmutable::now();
            $previous = $locked->ends_at;
            $alreadyEnded = $locked->hasEnded();

            if ($locked->status === ClassroomStatus::Active) {
                // Same transaction and the same class row lock (re-entrant).
                $archived = $this->lifecycle->archive($locked->id, $admin, early: ! $alreadyEnded);
                $locked = $archived ?? $locked->refresh();
            }

            $locked->update(['ended_by_admin_at' => $now]);

            AdminAudit::record($admin, 'classroom.admin_ended', $locked, $reason, [
                'host_workspace_id' => $locked->host_workspace_id,
                'previous_ends_at' => $previous->toAtomString(),
                'already_ended' => $alreadyEnded,
            ]);

            return $locked;
        });
    }
}
