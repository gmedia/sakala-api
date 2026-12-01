<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Actions\Workspace\WorkspaceOwnership;
use App\Enums\ClassroomStaffRole;
use App\Models\Classroom;
use App\Models\ClassroomStaff;
use App\Models\User;
use App\Services\Learn\ClassroomStaffAccess;
use App\Support\Admin\AdminAudit;
use Illuminate\Support\Facades\DB;

/**
 * An admin takes a teacher or mentor off a class (ADR-026, slice A6),
 * including the last teacher, which no other path allows
 * (CLASSROOM_LAST_TEACHER). The way out when the last teacher cannot be
 * reached and stands in the way of their team or account: afterwards the
 * class has no teacher until an admin appoints one
 * (AppointClassroomTeacherAction), and the end-of-class sweep still ends
 * it. Their `viewer` rows in every class seat go in the same transaction.
 *
 * Lock order as RemoveClassroomStaffAction: the host, then the class.
 */
final class RevokeClassroomStaffByAdminAction
{
    public function __construct(
        private readonly ClassroomStaffAccess $staffAccess,
    ) {}

    public function handle(User $admin, Classroom $classroom, ClassroomStaff $staff, string $reason): void
    {
        DB::transaction(function () use ($admin, $classroom, $staff, $reason): void {
            WorkspaceOwnership::lock($classroom->host()->firstOrFail());

            /** @var Classroom $locked */
            $locked = Classroom::query()->whereKey($classroom->id)->lockForUpdate()->firstOrFail();

            /** @var ClassroomStaff $row */
            $row = $locked->staff()->whereKey($staff->id)->firstOrFail();

            $teachers = $locked->staff()->where('role', ClassroomStaffRole::Teacher)->count();
            $wasLastTeacher = $row->role === ClassroomStaffRole::Teacher && $teachers === 1;

            $this->staffAccess->revokeSeats($locked, $row->user_id);
            $row->delete();

            AdminAudit::record($admin, 'classroom.admin_staff_revoked', $locked, $reason, [
                'host_workspace_id' => $locked->host_workspace_id,
                'member_user_id' => $row->user_id,
                'role' => $row->role->value,
                'was_last_teacher' => $wasLastTeacher,
            ]);
        });
    }
}
