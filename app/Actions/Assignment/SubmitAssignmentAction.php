<?php

declare(strict_types=1);

namespace App\Actions\Assignment;

use App\Enums\DeploymentStatus;
use App\Exceptions\Classroom\AssignmentNothingDeployedException;
use App\Exceptions\Classroom\AssignmentPastDueException;
use App\Exceptions\Classroom\AssignmentProjectMissingException;
use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Models\Assignment;
use App\Models\AssignmentSubmission;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use App\Support\Learn\AssignmentAudit;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * "Kumpulkan" (ADR-026, decision 9). Records the deployment the linked
 * project has now: the newest one still queued or building when there is
 * one, else the active one, with its commit and the time the request
 * arrived. `late` compares that time with `due_at`, so a build that is still
 * in the queue at the due date does not make the work late. Taken whatever
 * the last check said. Submitting again overwrites the row; every
 * submission is on the audit trail.
 */
final class SubmitAssignmentAction
{
    /**
     * @throws ClassroomArchivedException
     * @throws AuthorizationException
     * @throws AssignmentProjectMissingException
     * @throws AssignmentPastDueException
     * @throws AssignmentNothingDeployedException
     */
    public function handle(User $actor, Assignment $assignment): AssignmentSubmission
    {
        $pressedAt = CarbonImmutable::now();

        return DB::transaction(function () use ($actor, $assignment, $pressedAt): AssignmentSubmission {
            $enrollment = AssignmentParticipantLock::enrollment($actor, $assignment);

            $submission = AssignmentSubmission::query()
                ->where('assignment_id', $assignment->id)
                ->where('enrollment_id', $enrollment->id)
                ->first();
            $project = $submission?->project_id === null ? null : Project::query()->find($submission->project_id);

            if ($submission === null || $project === null) {
                throw new AssignmentProjectMissingException;
            }

            $late = $pressedAt->greaterThan($assignment->due_at);

            if ($late && ! $assignment->allows_late) {
                throw new AssignmentPastDueException($assignment->due_at->toAtomString());
            }

            $deployment = $this->deploymentToSubmit($project);

            if ($deployment === null) {
                throw new AssignmentNothingDeployedException;
            }

            $resubmitted = $submission->submitted_at !== null;
            $submission->update([
                'submitted_at' => $pressedAt,
                'submitted_deployment_id' => $deployment->id,
                'submitted_commit_sha' => $deployment->commit_sha,
                'late' => $late,
            ]);

            AssignmentAudit::record($actor, 'assignment.submitted', $assignment, [
                'enrollment_id' => $enrollment->id,
                'deployment_id' => $deployment->id,
                'late' => $late,
                'resubmitted' => $resubmitted,
            ]);

            return $submission;
        });
    }

    private function deploymentToSubmit(Project $project): ?Deployment
    {
        $inProgress = Deployment::query()
            ->where('project_id', $project->id)
            ->whereIn('status', DeploymentStatus::activeCases())
            ->orderByDesc('sequence')
            ->first();

        if ($inProgress !== null) {
            return $inProgress;
        }

        return $project->active_deployment_id === null ? null : Deployment::query()->find($project->active_deployment_id);
    }
}
