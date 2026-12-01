<?php

declare(strict_types=1);

namespace App\Services\Learn;

use App\Enums\AssignmentCheckTrigger;
use App\Jobs\Learn\RunAssignmentCheckJob;
use App\Models\AssignmentSubmission;
use App\Models\Deployment;
use App\Models\Project;

/**
 * Queues the check of an assignment when a deployment of its linked project
 * succeeds and becomes the one serving it (TransitionDeploymentAction). One
 * indexed lookup per successful deployment while Learn is on; nothing while
 * it is off.
 */
final class AssignmentCheckDispatcher
{
    public function afterDeploymentSucceeded(Project $project, Deployment $deployment): void
    {
        if (! ClassroomRules::enabled()) {
            return;
        }

        $submissionId = AssignmentSubmission::query()->where('project_id', $project->id)->value('id');

        if ($submissionId === null) {
            return;
        }

        RunAssignmentCheckJob::dispatch((string) $submissionId, $deployment->id, AssignmentCheckTrigger::Deploy);
    }
}
