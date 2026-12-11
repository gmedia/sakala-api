<?php

declare(strict_types=1);

namespace App\Actions\Assignment;

use App\Enums\AssignmentCheckTrigger;
use App\Enums\ProjectStatus;
use App\Enums\RuntimeStatus;
use App\Jobs\Learn\RunAssignmentCheckJob;
use App\Models\AssignmentCheck;
use App\Models\AssignmentSubmission;
use App\Models\Project;
use App\Services\Learn\AssignmentCheckRunner;
use App\Services\Learn\AssignmentRules;
use App\Services\Learn\ClassroomRules;
use App\Support\Learn\AssignmentCheckUrl;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * Runs one assignment check and records it (ADR-026, decision 8), keeping
 * the newest AssignmentRules::CHECKS_KEPT per submission.
 *
 * Makes no request, and records nothing, when Learn is off, the submission
 * or its project is gone, the deployment it was asked for no longer serves
 * the project (a newer one has its own check), or the project is not
 * running: a check never wakes a project. The request runs outside any
 * transaction; a result is dropped when another deployment became active
 * while the request ran.
 *
 * A check after a deploy that the Edge answers 404, 502, or 503 is not
 * recorded but queued again with a short delay, at most
 * AssignmentRules::DEPLOY_CHECK_RETRY_DELAYS_SECONDS (about 30 seconds in
 * all): the first deploy of a new project succeeds a few seconds before the
 * Edge routes it. The last try is recorded whatever it answers.
 */
final class RunAssignmentCheckAction
{
    public function __construct(
        private readonly AssignmentCheckUrl $urls,
        private readonly AssignmentCheckRunner $runner,
    ) {}

    public function handle(string $submissionId, string $deploymentId, AssignmentCheckTrigger $trigger, int $attempt = 0): ?AssignmentCheck
    {
        if (! ClassroomRules::enabled()) {
            return null;
        }

        $submission = AssignmentSubmission::query()->with('assignment:id,check_path')->find($submissionId);
        $project = $submission?->project_id === null ? null : Project::query()->find($submission->project_id);

        if ($submission === null || $project === null || $submission->assignment === null) {
            return null;
        }

        if ($project->active_deployment_id !== $deploymentId
            || $project->status !== ProjectStatus::Active
            || $project->runtime_status !== RuntimeStatus::Running) {
            return null;
        }

        try {
            $url = $this->urls->for($project, $submission->assignment->check_path);
        } catch (LogicException $exception) {
            Log::warning('An assignment check was not made: its URL is not safe.', ['submission_id' => $submission->id, 'reason' => $exception->getMessage()]);

            return null;
        }

        $outcome = $this->runner->run($url);
        $retryIn = AssignmentRules::deployCheckRetryDelay($trigger, $outcome->httpStatus, $attempt);

        if ($retryIn !== null) {
            RunAssignmentCheckJob::dispatch($submission->id, $deploymentId, $trigger, $attempt + 1)->delay($retryIn);

            return null;
        }

        return DB::transaction(function () use ($submission, $project, $deploymentId, $trigger, $outcome): ?AssignmentCheck {
            // The request took up to 10 seconds. A deployment activated meanwhile
            // has its own check, so this answer, about the deployment before
            // it, is thrown away instead of recorded as the newest (review of
            // PR #234).
            $serving = Project::query()->whereKey($project->id)->value('active_deployment_id');

            if ($serving !== $deploymentId) {
                return null;
            }

            $check = AssignmentCheck::query()->create([
                'submission_id' => $submission->id,
                'deployment_id' => $deploymentId,
                'trigger' => $trigger,
                'result' => $outcome->result,
                'http_status' => $outcome->httpStatus,
                'duration_ms' => $outcome->durationMs,
                'checked_at' => now(),
            ]);

            $oldestKept = AssignmentCheck::query()
                ->where('submission_id', $submission->id)
                ->orderByDesc('id')
                ->skip(AssignmentRules::CHECKS_KEPT - 1)
                ->value('id');

            if ($oldestKept !== null) {
                AssignmentCheck::query()->where('submission_id', $submission->id)->where('id', '<', $oldestKept)->delete();
            }

            return $check;
        });
    }
}
