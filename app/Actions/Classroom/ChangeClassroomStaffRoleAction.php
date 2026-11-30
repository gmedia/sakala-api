<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Actions\Workspace\WorkspaceOwnership;
use App\Enums\ClassroomStaffRole;
use App\Exceptions\Classroom\ClassroomLastTeacherException;
use App\Exceptions\Classroom\ClassroomStaffNotEligibleException;
use App\Models\Classroom;
use App\Models\ClassroomStaff;
use App\Models\User;
use App\Services\Learn\ClassroomStaffAccess;
use App\Support\Learn\ClassroomAudit;
use Illuminate\Support\Facades\DB;

/**
 * Makes a mentor a teacher or a teacher a mentor (ADR-026). Both are
 * `viewer` in every class seat, so the seats do not change. A new teacher
 * must be an `owner` or `member` of the host; the last teacher cannot become
 * a mentor. Lock order: the host, then the class.
 */
final class ChangeClassroomStaffRoleAction
{
    public function __construct(
        private readonly ClassroomStaffAccess $staffAccess,
    ) {}

    /**
     * @throws ClassroomStaffNotEligibleException
     * @throws ClassroomLastTeacherException
     */
    public function handle(User $actor, Classroom $classroom, ClassroomStaff $staff, ClassroomStaffRole $role): ClassroomStaff
    {
        return DB::transaction(function () use ($actor, $classroom, $staff, $role): ClassroomStaff {
            $host = WorkspaceOwnership::lock($classroom->host()->firstOrFail());

            /** @var Classroom $locked */
            $locked = Classroom::query()->whereKey($classroom->id)->lockForUpdate()->firstOrFail();

            /** @var ClassroomStaff $row */
            $row = $locked->staff()->whereKey($staff->id)->with('user')->firstOrFail();
            $previous = $row->role;

            if ($previous === $role) {
                return $row;
            }

            if ($role === ClassroomStaffRole::Teacher) {
                $member = $row->user;

                if ($member === null || ! ClassroomStaffAccess::qualifies($role, $host->roleOf($member))) {
                    throw new ClassroomStaffNotEligibleException(asTeacher: true);
                }
            } else {
                $this->staffAccess->ensureAnotherTeacher($locked, $row->user_id);
            }

            $row->update(['role' => $role]);

            ClassroomAudit::record($actor, 'classroom.staff_role_changed', $locked, [
                'member_user_id' => $row->user_id,
                'from' => $previous->value,
                'to' => $role->value,
            ]);

            return $row;
        });
    }
}
