<?php

declare(strict_types=1);

namespace App\Services\Learn;

use App\Enums\AssignmentCheckTrigger;
use App\Jobs\Learn\RunAssignmentCheckJob;
use App\Models\AssignmentSubmission;
use App\Models\Deployment;
use App\Models\Project;
use Illuminate\Support\Facades\DB;

/**
 * Queues the check of an assignment when a deployment of its linked project
 * succeeds and becomes the one serving it (TransitionDeploymentAction).
 *
 * Called inside the deploy transaction, but the lookup and the dispatch run
 * after it commits, and any error there is reported and swallowed, like
 * UserNotifier's emails: Learn must never fail or roll back a deployment
 * (review of PR #234). One indexed lookup per successful deployment while
 * Learn is on; nothing while it is off.
 */
final class AssignmentCheckDispatcher
{
    public function afterDeploymentSucceeded(Project $project, Deployment $deployment): void
    {
        if (! ClassroomRules::enabled()) {
            return;
        }

        $projectId = $project->id;
        $deploymentId = $deployment->id;

        DB::afterCommit(static fn () => rescue(static function () use ($projectId, $deploymentId): void {
            // Its own (nested: a savepoint) transaction, so a failed lookup
            // never leaves an enclosing PostgreSQL transaction aborted.
            $submissionId = DB::transaction(static fn (): mixed => AssignmentSubmission::query()->where('project_id', $projectId)->value('id'));

            if ($submissionId !== null) {
                RunAssignmentCheckJob::dispatch((string) $submissionId, $deploymentId, AssignmentCheckTrigger::Deploy);
            }
        }, report: true));
    }
}
