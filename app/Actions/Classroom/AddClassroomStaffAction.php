<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Actions\Workspace\WorkspaceOwnership;
use App\Enums\ClassroomStaffRole;
use App\Exceptions\Classroom\ClassroomAlreadyStaffException;
use App\Exceptions\Classroom\ClassroomStaffNotEligibleException;
use App\Models\Classroom;
use App\Models\ClassroomStaff;
use App\Models\User;
use App\Services\Learn\ClassroomStaffAccess;
use App\Support\Learn\ClassroomAudit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Adds a teacher or mentor to a class (ADR-026, design section 4): a teacher
 * must be an `owner` or `member` of the host, a mentor any member. They
 * become a `viewer` of every class seat of the class in the same
 * transaction.
 *
 * Lock order, as every class path: the new staff member's user row (FOR KEY
 * SHARE, which only an account deletion conflicts with), the host, then the
 * class. Leaving the host and joining take the same host and class locks, so
 * a membership change or a new seat at the same moment is either seen here
 * or sees the new staff row. The unique index on (class, user) is the last
 * line.
 */
final class AddClassroomStaffAction
{
    /** PostgreSQL row lock that only conflicts with deleting the row or changing its key. Ignored on SQLite. */
    private const KEY_SHARE = 'for key share';

    private const STAFF_UNIQUE_INDEX = 'classroom_staff_classroom_id_user_id_unique';

    public function __construct(
        private readonly ClassroomStaffAccess $staffAccess,
    ) {}

    /**
     * @throws ClassroomStaffNotEligibleException
     * @throws ClassroomAlreadyStaffException
     */
    public function handle(User $actor, Classroom $classroom, int $userId, ClassroomStaffRole $role): ClassroomStaff
    {
        try {
            return DB::transaction(function () use ($actor, $classroom, $userId, $role): ClassroomStaff {
                $member = User::query()->whereKey($userId)->lock(self::KEY_SHARE)->first();
                $host = WorkspaceOwnership::lock($classroom->host()->firstOrFail());

                /** @var Classroom $locked */
                $locked = Classroom::query()->whereKey($classroom->id)->lockForUpdate()->firstOrFail();

                if ($member === null || ! ClassroomStaffAccess::qualifies($role, $host->roleOf($member))) {
                    throw new ClassroomStaffNotEligibleException($role === ClassroomStaffRole::Teacher);
                }

                if (ClassroomStaff::query()->where('classroom_id', $locked->id)->where('user_id', $member->id)->exists()) {
                    throw new ClassroomAlreadyStaffException;
                }

                $staff = ClassroomStaff::query()->create([
                    'classroom_id' => $locked->id,
                    'user_id' => $member->id,
                    'role' => $role,
                ]);

                $this->staffAccess->grantSeats($locked, $member->id);

                ClassroomAudit::record($actor, 'classroom.staff_added', $locked, [
                    'member_user_id' => $member->id,
                    'role' => $role->value,
                ]);

                return $staff->setRelation('user', $member);
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            if (str_contains($exception->getMessage(), self::STAFF_UNIQUE_INDEX)) {
                throw new ClassroomAlreadyStaffException;
            }

            throw $exception;
        }
    }
}
