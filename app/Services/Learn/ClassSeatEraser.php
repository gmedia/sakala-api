<?php

declare(strict_types=1);

namespace App\Services\Learn;

use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\WorkspaceType;
use App\Models\AssignmentSubmission;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\Workspace;
use App\Services\Workspace\WorkspaceContentEraser;
use App\Support\Learn\ClassroomAudit;
use App\Support\Workspace\WorkspaceAudit;
use Illuminate\Support\Facades\DB;

/**
 * Deletes one participant's class seat and what the class kept about them
 * (ADR-026, slice A5): at the class's `purge_at`, or 14 days after a teacher
 * removed the participant. The seat goes the way a personal workspace goes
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

    public function __construct(
        private readonly WorkspaceContentEraser $eraser,
    ) {}

    /** @return bool Whether the seat is gone and the enrollment cleared. */
    public function erase(ClassroomEnrollment $enrollment, string $reason): bool
    {
        $seatId = $enrollment->seat_workspace_id;

        if ($seatId !== null) {
            $this->eraser->requestDeletion([$seatId], self::ACTOR_ID, $reason);
        }

        return DB::transaction(function () use ($enrollment, $seatId, $reason): bool {
            /** @var Workspace|null $seat */
            $seat = $seatId === null ? null : Workspace::query()->whereKey($seatId)->lockForUpdate()->first();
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

            $locked->update([
                'status' => $locked->status === ClassroomEnrollmentStatus::Removed ? ClassroomEnrollmentStatus::Removed : ClassroomEnrollmentStatus::Ended,
                ...self::clearedAttributes(),
            ]);

            /** @var Classroom|null $classroom */
            $classroom = Classroom::query()->find($locked->classroom_id);

            if ($classroom !== null) {
                ClassroomAudit::record(null, 'classroom.seat_deleted', $classroom, [
                    'enrollment_id' => $locked->id,
                    'seat_workspace_id' => $seatId,
                    'reason' => $reason,
                ]);
            }

            if ($seat !== null) {
                WorkspaceAudit::record(null, 'workspace.deleted', $seat, ['reason' => $reason, 'type' => WorkspaceType::ClassSeat->value]);
                $seat->delete();
            }

            return true;
        });
    }

    /**
     * What an enrollment keeps about a person, cleared: the student number,
     * the CSV row, the invitation token, the account, and the seat.
     *
     * @return array<string, null>
     */
    public static function clearedAttributes(): array
    {
        return [
            'student_number' => null,
            'invited_name' => null,
            'invited_email' => null,
            'invite_token_hash' => null,
            'invite_expires_at' => null,
            'user_id' => null,
            'seat_workspace_id' => null,
        ];
    }
}
