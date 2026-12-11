<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Actions\Workspace\WorkspaceOwnership;
use App\Enums\ClassroomStaffRole;
use App\Exceptions\Classroom\ClassroomStaffNotEligibleException;
use App\Models\Classroom;
use App\Models\ClassroomStaff;
use App\Models\User;
use App\Services\Learn\ClassroomStaffAccess;
use App\Support\Admin\AdminAudit;
use Illuminate\Support\Facades\DB;

/**
 * An admin makes a member of the host a teacher of the class (ADR-026, slice
 * A6): the way out when the last teacher cannot be reached (design section
 * 20, A2 item 1). The same rule as a teacher adding staff applies: the person
 * must be an `owner` or `member` of the host. A mentor becomes a teacher in
 * place; anyone else becomes staff and a `viewer` of every class seat in the
 * same transaction. Someone already a teacher is left as they are, without an
 * audit event.
 *
 * Lock order as AddClassroomStaffAction: the account (FOR KEY SHARE), the
 * host, then the class.
 */
final class AppointClassroomTeacherAction
{
    /** PostgreSQL row lock that only conflicts with deleting the row or changing its key. Ignored on SQLite. */
    private const KEY_SHARE = 'for key share';

    public function __construct(
        private readonly ClassroomStaffAccess $staffAccess,
    ) {}

    /** @throws ClassroomStaffNotEligibleException */
    public function handle(User $admin, Classroom $classroom, int $userId, string $reason): ClassroomStaff
    {
        return DB::transaction(function () use ($admin, $classroom, $userId, $reason): ClassroomStaff {
            $member = User::query()->whereKey($userId)->lock(self::KEY_SHARE)->first();
            $host = WorkspaceOwnership::lock($classroom->host()->firstOrFail());

            /** @var Classroom $locked */
            $locked = Classroom::query()->whereKey($classroom->id)->lockForUpdate()->firstOrFail();

            if ($member === null || ! ClassroomStaffAccess::qualifies(ClassroomStaffRole::Teacher, $host->roleOf($member))) {
                throw new ClassroomStaffNotEligibleException(asTeacher: true);
            }

            $staff = ClassroomStaff::query()->where('classroom_id', $locked->id)->where('user_id', $member->id)->first();
            $previous = $staff?->role;

            if ($previous === ClassroomStaffRole::Teacher) {
                return $staff->setRelation('user', $member);
            }

            if ($staff !== null) {
                $staff->update(['role' => ClassroomStaffRole::Teacher]);
            } else {
                $staff = ClassroomStaff::query()->create([
                    'classroom_id' => $locked->id,
                    'user_id' => $member->id,
                    'role' => ClassroomStaffRole::Teacher,
                ]);
                $this->staffAccess->grantSeats($locked, $member->id);
            }

            AdminAudit::record($admin, 'classroom.admin_teacher_appointed', $locked, $reason, [
                'host_workspace_id' => $locked->host_workspace_id,
                'member_user_id' => $member->id,
                'previous_role' => $previous?->value,
            ]);

            return $staff->setRelation('user', $member);
        }, 3);
    }
}
