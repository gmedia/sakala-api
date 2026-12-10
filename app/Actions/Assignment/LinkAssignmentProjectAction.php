<?php

declare(strict_types=1);

namespace App\Actions\Assignment;

use App\Exceptions\Classroom\AssignmentProjectInvalidException;
use App\Exceptions\Classroom\AssignmentProjectTakenException;
use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Models\Assignment;
use App\Models\AssignmentSubmission;
use App\Models\Project;
use App\Models\User;
use App\Support\Learn\AssignmentAudit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Links a project in the caller's own class seat to an assignment. The
 * project is looked up inside the seat of the caller's enrollment, never by
 * a workspace the client names, so a project of another seat, a personal
 * workspace, or a team is refused with one answer. A project serves one
 * assignment at most (unique index, mapped to ASSIGNMENT_PROJECT_TAKEN).
 *
 * Linking another project clears a submission already made: it named a
 * deployment of the previous project, so the participant submits again.
 */
final class LinkAssignmentProjectAction
{
    /**
     * @throws ClassroomArchivedException
     * @throws AuthorizationException
     * @throws AssignmentProjectInvalidException
     * @throws AssignmentProjectTakenException
     */
    public function handle(User $actor, Assignment $assignment, string $projectId): AssignmentSubmission
    {
        return DB::transaction(function () use ($actor, $assignment, $projectId): AssignmentSubmission {
            $enrollment = AssignmentParticipantLock::enrollment($actor, $assignment);

            // FOR SHARE, after the enrollment: a move out of the seat (which
            // holds the project FOR UPDATE) finishes first, and the workspace
            // is compared again on the row as locked, so a project that just
            // left the seat is never linked (slice A5).
            $project = Project::query()
                ->whereKey($projectId)
                ->sharedLock()
                ->first();

            if ($project === null || $project->workspace_id !== $enrollment->seat_workspace_id) {
                throw new AssignmentProjectInvalidException;
            }

            $elsewhere = AssignmentSubmission::query()
                ->where('project_id', $project->id)
                ->where('assignment_id', '!=', $assignment->id)
                ->value('assignment_id');

            if ($elsewhere !== null) {
                throw new AssignmentProjectTakenException((string) $elsewhere);
            }

            $submission = AssignmentSubmission::query()->firstOrNew([
                'assignment_id' => $assignment->id,
                'enrollment_id' => $enrollment->id,
            ]);

            if ($submission->exists && $submission->project_id === $project->id) {
                return $submission;
            }

            $previous = $submission->project_id;
            $cleared = $submission->submitted_at !== null;
            $submission->fill([
                'project_id' => $project->id,
                'submitted_at' => null,
                'submitted_deployment_id' => null,
                'submitted_commit_sha' => null,
                'late' => null,
                // Linking again after a move starts over (slice A5).
                'project_moved_at' => null,
            ]);

            try {
                // A savepoint, so PostgreSQL can still answer after a violation.
                DB::transaction(fn () => $submission->save());
            } catch (UniqueConstraintViolationException) {
                throw new AssignmentProjectTakenException((string) AssignmentSubmission::query()->where('project_id', $project->id)->value('assignment_id'));
            }

            AssignmentAudit::record($actor, 'assignment.project_linked', $assignment, [
                'enrollment_id' => $enrollment->id,
                'project_id' => $project->id,
                'previous_project_id' => $previous,
                'submission_cleared' => $cleared,
            ]);

            return $submission;
        });
    }
}
