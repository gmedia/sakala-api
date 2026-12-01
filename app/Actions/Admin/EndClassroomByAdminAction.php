<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Models\Classroom;
use App\Models\User;
use App\Support\Admin\AdminAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * An admin ends a class now (ADR-026, slice A6), for example when its last
 * teacher cannot be reached: `ends_at` becomes now and `ended_by_admin_at`
 * is set. From then on the class is over everywhere that reads `ends_at`
 * (joining, links, assignment and submission writes answer
 * CLASSROOM_ARCHIVED, and the teacher survey opens), the end-of-class sweep
 * takes it from there, and its teachers cannot move `ends_at` to open it
 * again (CLASSROOM_ENDED_BY_ADMIN); only ReopenClassroomByAdminAction can.
 *
 * A class that already ended on its own keeps its `ends_at` and only gets
 * the mark, so its teachers cannot reopen it either. A class an admin already
 * ended is left as it is, without an audit event, so a retried request
 * changes nothing. Locks only the class row.
 */
final class EndClassroomByAdminAction
{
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

            $locked->update([
                'ends_at' => $alreadyEnded ? $previous : $now,
                'ended_by_admin_at' => $now,
            ]);

            AdminAudit::record($admin, 'classroom.admin_ended', $locked, $reason, [
                'host_workspace_id' => $locked->host_workspace_id,
                'previous_ends_at' => $previous->toAtomString(),
                'already_ended' => $alreadyEnded,
            ]);

            return $locked;
        });
    }
}
