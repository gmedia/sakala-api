<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Exceptions\Classroom\ClassroomNotEndedException;
use App\Models\Classroom;
use App\Models\User;
use App\Support\Admin\AdminAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * An admin opens an ended class again (ADR-026, slice A6) with a new
 * `ends_at` in the future, and clears `ended_by_admin_at`, so its teachers
 * manage the end date again. The only way to undo EndClassroomByAdminAction.
 * The class link and invitations stay as they are; a teacher makes a new link
 * when needed. Locks only the class row.
 */
final class ReopenClassroomByAdminAction
{
    /** @throws ClassroomNotEndedException */
    public function handle(User $admin, Classroom $classroom, CarbonImmutable $endsAt, string $reason): Classroom
    {
        return DB::transaction(function () use ($admin, $classroom, $endsAt, $reason): Classroom {
            /** @var Classroom $locked */
            $locked = Classroom::query()->whereKey($classroom->id)->lockForUpdate()->firstOrFail();

            if (! $locked->hasEnded()) {
                throw new ClassroomNotEndedException;
            }

            $previous = $locked->ends_at;
            $wasEndedByAdmin = $locked->ended_by_admin_at !== null;
            $locked->update(['ends_at' => $endsAt, 'ended_by_admin_at' => null]);

            AdminAudit::record($admin, 'classroom.admin_reopened', $locked, $reason, [
                'host_workspace_id' => $locked->host_workspace_id,
                'previous_ends_at' => $previous->toAtomString(),
                'was_ended_by_admin' => $wasEndedByAdmin,
            ]);

            return $locked;
        });
    }
}
