<?php

declare(strict_types=1);

namespace App\Services\Learn;

use App\Enums\ClassroomStaffRole;
use App\Enums\WorkspaceRole;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\ClassroomStaff;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Support\Learn\ClassroomAudit;

/**
 * Who of a class's staff may read its class seats (ADR-026): a teacher while
 * an `owner` or `member` of the host, a mentor while any member of it. A
 * seat's `viewer` rows for staff are derived from this, and nothing else
 * gives them access, so they are added and taken away here only.
 *
 * Lock order of every class path: users, then workspaces (the host), then
 * classrooms, then limit_profiles.
 */
final class ClassroomStaffAccess
{
    /**
     * Staff of the class who may read its seats now, by user ID.
     *
     * @return list<int>
     */
    public function validStaffUserIds(Classroom $classroom): array
    {
        /** @var list<int> */
        return ClassroomStaff::query()
            ->join('workspace_members', fn ($join) => $join
                ->on('workspace_members.user_id', '=', 'classroom_staff.user_id')
                ->where('workspace_members.workspace_id', '=', $classroom->host_workspace_id))
            ->where('classroom_staff.classroom_id', $classroom->id)
            ->where(fn ($query) => $query
                ->where('classroom_staff.role', ClassroomStaffRole::Mentor->value)
                ->orWhereIn('workspace_members.role', WorkspaceRole::projectManagerValues()))
            ->orderBy('classroom_staff.user_id')
            ->pluck('classroom_staff.user_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * After $userId left the host, was removed, was demoted, or lost the
     * account: in every class of the host where that person is staff and no
     * longer qualifies, their `viewer` rows in the class seats and their
     * staff row go, in the caller's transaction. The caller holds the host row
     * lock; the classes are locked here, in ID order, so a join running at
     * the same moment either sees the person gone or is cleaned up after.
     */
    public function dropLapsedStaff(?User $actor, Workspace $host, int $userId, string $reason): void
    {
        $hostRole = WorkspaceMember::query()
            ->where('workspace_id', $host->id)
            ->where('user_id', $userId)
            ->first(['id', 'role'])
            ?->role;

        $classrooms = Classroom::query()
            ->where('host_workspace_id', $host->id)
            ->whereHas('staff', fn ($staff) => $staff->where('user_id', $userId))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($classrooms as $classroom) {
            $staff = ClassroomStaff::query()->where('classroom_id', $classroom->id)->where('user_id', $userId)->first();

            if ($staff === null || ($hostRole !== null && ($staff->role === ClassroomStaffRole::Mentor || $hostRole->managesProjects()))) {
                continue;
            }

            WorkspaceMember::query()
                ->whereIn('workspace_id', ClassroomEnrollment::query()
                    ->select('seat_workspace_id')
                    ->where('classroom_id', $classroom->id)
                    ->whereNotNull('seat_workspace_id'))
                ->where('user_id', $userId)
                ->where('role', WorkspaceRole::Viewer)
                ->delete();

            $staff->delete();

            ClassroomAudit::record($actor, 'classroom.staff_removed', $classroom, [
                'member_user_id' => $userId,
                'role' => $staff->role->value,
                'reason' => $reason,
            ]);
        }
    }
}
