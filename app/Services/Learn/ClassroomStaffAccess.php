<?php

declare(strict_types=1);

namespace App\Services\Learn;

use App\Actions\ApiToken\RevokeMembershipApiTokensAction;
use App\Enums\ClassroomStaffRole;
use App\Enums\ClassroomStatus;
use App\Enums\WorkspaceRole;
use App\Exceptions\Classroom\ClassroomLastTeacherException;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\ClassroomStaff;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Support\Learn\ClassroomAudit;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who of a class's staff may read its class seats (ADR-026): a teacher while
 * an `owner` or `member` of the host, a mentor while any member of it. A
 * seat's `viewer` rows for staff are derived from this, and nothing else
 * gives them access, so they are added and taken away here only.
 *
 * It also keeps the rule that a class always has a teacher: every path that
 * takes a teacher away (removing staff, a role change, leaving or losing the
 * host, deleting the account) refuses with CLASSROOM_LAST_TEACHER when the
 * person is the last teacher of a class that is not purged.
 *
 * Lock order of every class path: users, then workspaces (the host), then
 * classrooms, then limit_profiles.
 */
final class ClassroomStaffAccess
{
    /** PostgreSQL row lock that only conflicts with deleting the row or changing its key. Ignored on SQLite. */
    private const KEY_SHARE = 'for key share';

    public function __construct(
        private readonly RevokeMembershipApiTokensAction $revokeTokens,
    ) {}

    /**
     * Whether a person with $hostRole in the host may hold $role in its classes.
     */
    public static function qualifies(ClassroomStaffRole $role, ?WorkspaceRole $hostRole): bool
    {
        if ($hostRole === null) {
            return false;
        }

        return $role === ClassroomStaffRole::Mentor || $hostRole->managesProjects();
    }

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
     * Makes $userId a `viewer` of every class seat of the class it has no
     * membership in yet. A staff member who is also a participant stays the
     * owner of their own seat. The caller holds the class row lock.
     */
    public function grantSeats(Classroom $classroom, int $userId): void
    {
        $candidateIds = $this->seatIdsOf($classroom)
            ->whereNotIn('seat_workspace_id', WorkspaceMember::query()->select('workspace_id')->where('user_id', $userId))
            ->orderBy('seat_workspace_id')
            ->pluck('seat_workspace_id')
            ->all();

        // FOR KEY SHARE, the lock the membership's foreign key would take
        // anyway, but first: a seat classrooms:sweep is deleting right now
        // (it holds the seat FOR UPDATE) is waited for and then skipped,
        // instead of failing the insert on a workspace that is gone.
        $seatIds = $candidateIds === [] ? [] : Workspace::query()
            ->whereKey($candidateIds)
            ->orderBy('id')
            ->lock(self::KEY_SHARE)
            ->pluck('id')
            ->all();

        foreach ($seatIds as $seatId) {
            WorkspaceMember::query()->create([
                'workspace_id' => $seatId,
                'user_id' => $userId,
                'role' => WorkspaceRole::Viewer,
            ]);
        }
    }

    /**
     * Removes the `viewer` rows of $userId in every class seat of the class,
     * with their personal access tokens for those seats (api #130). An `owner`
     * row (their own seat as a participant) stays. The caller holds the class
     * row lock.
     */
    public function revokeSeats(Classroom $classroom, int $userId): void
    {
        $rows = WorkspaceMember::query()
            ->whereIn('workspace_id', $this->seatIdsOf($classroom)->select('seat_workspace_id'))
            ->where('user_id', $userId)
            ->where('role', WorkspaceRole::Viewer);

        /** @var list<string> $seatIds */
        $seatIds = (clone $rows)->pluck('workspace_id')->all();

        $rows->delete();

        $this->revokeTokens->handle(null, $userId, $seatIds);
    }

    /**
     * Refuses when $userId is the last teacher of the class and the class is
     * not purged. The caller holds the class row lock (and the host's).
     *
     * @throws ClassroomLastTeacherException
     */
    public function ensureAnotherTeacher(Classroom $classroom, int $userId): void
    {
        if ($this->isLastTeacher($classroom, $userId)) {
            throw new ClassroomLastTeacherException([$classroom->id]);
        }
    }

    /**
     * Classes that would be left without a teacher if $user's account went.
     * With $lock the hosts of those classes, then the classes, are locked in
     * ID order first, so another teacher leaving at the same moment is either
     * seen or waits: two teachers can never both conclude the other one
     * stays.
     *
     * @return list<string>
     */
    public function classroomsLeftWithoutTeacherBy(User $user, bool $lock): array
    {
        $taught = Classroom::query()
            ->where('status', '!=', ClassroomStatus::Purged)
            ->whereIn('id', ClassroomStaff::query()->select('classroom_id')->where('user_id', $user->id)->where('role', ClassroomStaffRole::Teacher));

        if ($lock) {
            $hostIds = (clone $taught)->distinct()->pluck('host_workspace_id')->all();

            if ($hostIds !== []) {
                Workspace::query()->whereKey($hostIds)->orderBy('id')->lockForUpdate()->get(['id']);
            }
        }

        /** @var list<string> */
        return $taught
            ->orderBy('id')
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->get()
            ->filter(fn (Classroom $classroom): bool => $this->isLastTeacher($classroom, $user->id))
            ->pluck('id')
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
     *
     * When the person is the last teacher of any of those classes, nothing
     * changes and CLASSROOM_LAST_TEACHER names every such class.
     *
     * @throws ClassroomLastTeacherException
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

        $lapsed = [];

        foreach ($classrooms as $classroom) {
            $staff = ClassroomStaff::query()->where('classroom_id', $classroom->id)->where('user_id', $userId)->first();

            if ($staff !== null && ! self::qualifies($staff->role, $hostRole)) {
                $lapsed[] = [$classroom, $staff];
            }
        }

        $orphaned = array_values(array_map(
            static fn (array $pair): string => $pair[0]->id,
            array_filter($lapsed, fn (array $pair): bool => $this->isLastTeacher($pair[0], $userId)),
        ));

        if ($orphaned !== []) {
            throw new ClassroomLastTeacherException($orphaned);
        }

        foreach ($lapsed as [$classroom, $staff]) {
            $this->revokeSeats($classroom, $userId);
            $staff->delete();

            ClassroomAudit::record($actor, 'classroom.staff_removed', $classroom, [
                'member_user_id' => $userId,
                'role' => $staff->role->value,
                'reason' => $reason,
            ]);
        }
    }

    private function isLastTeacher(Classroom $classroom, int $userId): bool
    {
        if ($classroom->status === ClassroomStatus::Purged) {
            return false;
        }

        $teachers = ClassroomStaff::query()
            ->where('classroom_id', $classroom->id)
            ->where('role', ClassroomStaffRole::Teacher)
            ->pluck('user_id')
            ->map(static fn (mixed $id): int => (int) $id);

        return $teachers->contains($userId) && $teachers->count() === 1;
    }

    /** @return Builder<ClassroomEnrollment> */
    private function seatIdsOf(Classroom $classroom): Builder
    {
        return ClassroomEnrollment::query()
            ->where('classroom_id', $classroom->id)
            ->whereNotNull('seat_workspace_id');
    }
}
