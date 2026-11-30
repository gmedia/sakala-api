<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Actions\Workspace\WorkspaceOwnership;
use App\Exceptions\Classroom\ClassroomLastTeacherException;
use App\Models\Classroom;
use App\Models\ClassroomStaff;
use App\Models\User;
use App\Services\Learn\ClassroomStaffAccess;
use App\Support\Learn\ClassroomAudit;
use Illuminate\Support\Facades\DB;

/**
 * Takes a teacher or mentor off a class, the caller included (ADR-026): their
 * `viewer` rows in every class seat go in the same transaction, so their
 * access to the participants' projects ends with it. An `owner` row of
 * their own seat, when they also take part, stays. The last teacher cannot
 * be removed (CLASSROOM_LAST_TEACHER). Lock order: the host, then the class,
 * the order joining and leaving the host keep, so a join at the same moment
 * either finishes first and loses the viewer here, or starts after and never
 * adds it.
 */
final class RemoveClassroomStaffAction
{
    public function __construct(
        private readonly ClassroomStaffAccess $staffAccess,
    ) {}

    /**
     * @throws ClassroomLastTeacherException
     */
    public function handle(User $actor, Classroom $classroom, ClassroomStaff $staff): void
    {
        DB::transaction(function () use ($actor, $classroom, $staff): void {
            WorkspaceOwnership::lock($classroom->host()->firstOrFail());

            /** @var Classroom $locked */
            $locked = Classroom::query()->whereKey($classroom->id)->lockForUpdate()->firstOrFail();

            /** @var ClassroomStaff $row */
            $row = $locked->staff()->whereKey($staff->id)->firstOrFail();

            $this->staffAccess->ensureAnotherTeacher($locked, $row->user_id);
            $this->staffAccess->revokeSeats($locked, $row->user_id);
            $row->delete();

            ClassroomAudit::record($actor, 'classroom.staff_removed', $locked, [
                'member_user_id' => $row->user_id,
                'role' => $row->role->value,
                'reason' => $row->user_id === $actor->id ? 'left_classroom' : 'removed_by_teacher',
            ]);
        });
    }
}
