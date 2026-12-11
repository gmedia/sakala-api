<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Classroom;

use App\Data\Learn\AssignmentProgressData;
use App\Enums\DeploymentStatus;
use App\Enums\RuntimeStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Where one participant stands on one assignment, worked out when read
 * (docs/LEARN.md, "Status turunan"). Holds no grade, score, or grading
 * comment.
 *
 * @mixin AssignmentProgressData
 *
 * @property AssignmentProgressData $resource
 */
final class AssignmentProgressResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $progress = $this->resource;
        $submission = $progress->submission;
        $project = $progress->project;
        $deployment = $progress->latestDeployment;

        return [
            'status' => $progress->status,
            /** At which step the latest deployment failed; only when `status` is `failed`, else null. */
            'failure_category' => $progress->failureCategory,
            /** Null until a project is linked. */
            'submission_id' => $submission?->id,
            /**
             * The linked project; null when none is linked or it was deleted. `public_url` is the address people
             * open; `runtime_status` is the project's runtime status (for example `running` or `sleeping`);
             * `repository_url` (`https://github.com/owner/repo`, never with credentials) and `branch` are the
             * repository and branch it deploys, as `ProjectResource` shows them to every member of the seat.
             *
             * @var array{id: string, name: string, public_url: string, runtime_status: RuntimeStatus, repository_url: string, branch: string}|null
             */
            'project' => $project === null ? null : [
                'id' => $project->id,
                'name' => $project->name,
                'public_url' => $project->publicUrl(),
                'runtime_status' => $project->runtime_status,
                'repository_url' => $project->repository_url,
                'branch' => $project->branch,
            ],
            /** The exact URL a check requests: the project's platform address plus `check_path`. Null without a project. */
            'check_url' => $progress->checkUrl,
            /**
             * The project's newest deployment that was not cancelled; null without one.
             *
             * @var array{id: string, sequence: int, status: DeploymentStatus, commit_sha: string|null, created_at: string|null, finished_at: string|null}|null
             */
            'latest_deployment' => $deployment === null ? null : [
                'id' => $deployment->id,
                'sequence' => $deployment->sequence,
                'status' => $deployment->status,
                'commit_sha' => $deployment->commit_sha,
                'created_at' => $deployment->created_at?->toAtomString(),
                'finished_at' => $deployment->finished_at?->toAtomString(),
            ],
            /** The commit serving the project now (its active deployment); null when nothing serves. */
            'running_commit_sha' => $progress->runningCommitSha(),
            /** Whether "Kumpulkan" was pressed (and not cleared by linking another project). */
            'submitted' => $progress->submitted(),
            /** When "Kumpulkan" was last pressed; null before. */
            'submitted_at' => $submission?->submitted_at?->toAtomString(),
            /** The deployment recorded then: the newest still queued or building, else the active one. */
            'submitted_deployment_id' => $submission?->submitted_deployment_id,
            /** Its commit; null until known. */
            'submitted_commit_sha' => $progress->submittedCommitSha(),
            /** Whether `submitted_at` was after `due_at`; null before submitting. */
            'late' => $submission?->late,
            /**
             * When the participant moved the linked project to their personal workspace, which released the link
             * (`status` `moved`); null otherwise. Linking another project clears it.
             */
            'project_moved_at' => $submission?->project_moved_at?->toAtomString(),
            /** The newest check of this submission, of any deployment; null before the first. */
            'last_check' => $progress->lastCheck === null ? null : new AssignmentCheckResource($progress->lastCheck),
        ];
    }
}
