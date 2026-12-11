<?php

declare(strict_types=1);

namespace App\Services\Learn;

use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\WorkspaceType;
use App\Models\AssignmentSubmission;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Workspace\WorkspaceContentEraser;
use App\Support\Learn\ClassroomAudit;
use App\Support\Workspace\WorkspaceAudit;
use Illuminate\Support\Facades\DB;

/**
 * Deletes one participant's class seat and what the class kept about them
 * (ADR-026, slice A5): at the class's `purge_at`, 14 days after a teacher
 * removed the participant, or when a teacher deletes the class and the
 * removed participant's seat is already empty (DeleteClassroomAction). The
 * seat goes the way a personal workspace goes
 * with its account (WorkspaceContentEraser): projects through the normal
 * delete path (soft delete, purged after 30 days like any project, secrets
 * erased now), databases, buckets, and Valkey stores dropped on their nodes.
 * Then the seat and its memberships are deleted, the enrollment loses its
 * student number, CSV name and address, account, and seat, and its
 * submissions and their checks are deleted. The row stays, `ended` (or
 * `removed` for a removed participant), for the class's counts.
 *
 * Safe to repeat: when a project or a resource is still there (a drop a node
 * is still creating answers BUSY, a project created meanwhile), nothing is
 * deleted yet and the next sweep tries again. Locks: the seat workspace, then
 * the enrollment row (users, workspaces, classrooms, limit_profiles,
 * projects; enrollment rows after classrooms, and no class lock is taken
 * here).
 */
final class ClassSeatEraser
{
    /** `actor_id` of what the sweep deletes. */
    public const ACTOR_ID = 'scheduler:classrooms-sweep';

    /** Audit `reason`: the class reached `purge_at`. */
    public const REASON_CLASSROOM_PURGED = 'classroom_purged';

    /** Audit `reason`: the participant was removed 14 days ago. */
    public const REASON_PARTICIPANT_REMOVED = 'participant_removed';

    /** Audit `reason`: a teacher deleted the class while the removed participant's seat was already empty. */
    public const REASON_CLASSROOM_DELETED = 'classroom_deleted';

    public function __construct(
        private readonly WorkspaceContentEraser $eraser,
    ) {}

    /**
     * @param  User|null  $actor  Who caused it (a teacher deleting the class); null for the sweep.
     * @return bool Whether the seat is gone and the enrollment cleared.
     */
    public function erase(ClassroomEnrollment $enrollment, string $reason, ?User $actor = null): bool
    {
        $seatId = $enrollment->seat_workspace_id;

        // Only ever a class seat, whatever the enrollment row says: nothing
        // in any other workspace is asked to go.
        if ($seatId !== null && Workspace::query()->whereKey($seatId)->where('type', WorkspaceType::ClassSeat)->exists()) {
            $this->eraser->requestDeletion([$seatId], self::ACTOR_ID, $reason);
        }

        return DB::transaction(function () use ($enrollment, $seatId, $reason, $actor): bool {
            /** @var Workspace|null $seat */
            $seat = $seatId === null ? null : Workspace::query()->whereKey($seatId)->where('type', WorkspaceType::ClassSeat)->lockForUpdate()->first();
            /** @var ClassroomEnrollment|null $locked */
            $locked = ClassroomEnrollment::query()->whereKey($enrollment->id)->lockForUpdate()->first();

            // Changed since it was read (a second sweep, the account deleted): the next run reads it again.
            if ($locked === null || $locked->seat_workspace_id !== $seatId) {
                return false;
            }

            if ($seat !== null && $this->eraser->holdsContent([$seat->id])) {
                return false;
            }

            if ($seat !== null) {
                $this->eraser->releaseDeletedProjects([$seat->id]);
            }

            AssignmentSubmission::query()->where('enrollment_id', $locked->id)->delete();

            // A removed participant keeps only the link to their account until
            // the class is purged, so the class link keeps refusing them
            // (JoinClassroomAction); everything else about them goes now.
            $removed = $locked->status === ClassroomEnrollmentStatus::Removed;
            $locked->update([
                'status' => $removed ? ClassroomEnrollmentStatus::Removed : ClassroomEnrollmentStatus::Ended,
                ...self::clearedAttributes(keepAccount: $removed),
            ]);

            /** @var Classroom|null $classroom */
            $classroom = Classroom::query()->find($locked->classroom_id);

            if ($classroom !== null) {
                ClassroomAudit::record($actor, 'classroom.seat_deleted', $classroom, [
                    'enrollment_id' => $locked->id,
                    'seat_workspace_id' => $seatId,
                    'reason' => $reason,
                ]);
            }

            if ($seat !== null) {
                WorkspaceAudit::record($actor, 'workspace.deleted', $seat, ['reason' => $reason, 'type' => WorkspaceType::ClassSeat->value]);
                $seat->delete();
            }

            return true;
        });
    }

    /**
     * What an enrollment keeps about a person, cleared: the student number,
     * the CSV row, the invitation token, the account, and the seat. With
     * $keepAccount the account link stays (a removed participant, until the
     * class is purged).
     *
     * @return array<string, null>
     */
    public static function clearedAttributes(bool $keepAccount = false): array
    {
        $cleared = [
            'student_number' => null,
            'invited_name' => null,
            'invited_email' => null,
            'invite_token_hash' => null,
            'invite_expires_at' => null,
            'user_id' => null,
            'seat_workspace_id' => null,
        ];

        if ($keepAccount) {
            unset($cleared['user_id']);
        }

        return $cleared;
    }
}
