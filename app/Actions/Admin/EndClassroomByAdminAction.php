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
 * teacher cannot be reached: `ends_at` becomes now. From then on the class
 * is over everywhere that reads `ends_at` (joining, links, assignment and
 * submission writes answer CLASSROOM_ARCHIVED, and the teacher survey
 * opens), and the end-of-class sweep takes it from there: projects asleep,
 * `archived`, reminders, purge after `archive_days`.
 *
 * A class that has already ended is left as it is, without an audit event,
 * so a retried request changes nothing. Locks only the class row.
 */
final class EndClassroomByAdminAction
{
    public function handle(User $admin, Classroom $classroom, string $reason): Classroom
    {
        return DB::transaction(function () use ($admin, $classroom, $reason): Classroom {
            /** @var Classroom $locked */
            $locked = Classroom::query()->whereKey($classroom->id)->lockForUpdate()->firstOrFail();

            if ($locked->hasEnded()) {
                return $locked;
            }

            $previous = $locked->ends_at;
            $locked->update(['ends_at' => CarbonImmutable::now()]);

            AdminAudit::record($admin, 'classroom.admin_ended', $locked, $reason, [
                'host_workspace_id' => $locked->host_workspace_id,
                'previous_ends_at' => $previous->toAtomString(),
            ]);

            return $locked;
        });
    }
}
