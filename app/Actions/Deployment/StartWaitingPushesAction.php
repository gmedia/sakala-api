<?php

declare(strict_types=1);

namespace App\Actions\Deployment;

use App\Data\Deployment\WaitingPushClaimData;
use App\Data\GitHub\PushDeployOutcomeData;
use App\Enums\GithubInstallationStatus;
use App\Enums\ProjectStatus;
use App\Enums\PushDeployStatus;
use App\Enums\WaitingPushDropReason;
use App\Enums\WaitingPushReason;
use App\Models\Project;
use App\Models\WaitingPush;
use App\Services\Deployment\WaitingPushes;
use App\Services\GitHub\GithubBranchService;
use App\Services\GitHub\GithubCommitAncestry;
use App\Services\GitHub\PushDeployer;
use App\Services\Runtime\PilotRuntimeLimitService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Starts the waiting pushes of one workspace that fit now, longest waiting
 * first, and lets go of those nobody wants any more. Every push is checked
 * again from the start: what was true when it arrived may not be now.
 *
 * Safe to run at any time and by several workers at once: the limits are
 * counted under the workspace lock when a deployment is created, so one free
 * slot takes one push, and a push is claimed under the project lock
 * (WaitingPushes), so it starts once. Called outside any transaction, because
 * it asks GitHub.
 */
final class StartWaitingPushesAction
{
    /** How long a push waits after GitHub could not be asked, or something unexpected failed. */
    private const RETRY_AFTER_FAILURE_SECONDS = 120;

    public function __construct(
        private readonly WaitingPushes $waitingPushes,
        private readonly PushDeployer $deployer,
        private readonly PilotRuntimeLimitService $limits,
        private readonly GithubBranchService $branches,
        private readonly GithubCommitAncestry $ancestry,
    ) {}

    public function handle(string $workspaceId): void
    {
        $ids = WaitingPush::query()
            ->where('workspace_id', $workspaceId)
            ->orderBy('waiting_since')
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $id) {
            // Read again: an earlier one may have taken a while.
            $waiting = WaitingPush::query()->whereKey($id)->first();

            if ($waiting === null) {
                continue;
            }

            try {
                $this->process($waiting);
            } catch (Throwable $exception) {
                // One project's failure must not keep the others waiting.
                report($exception);
                $this->waitingPushes->postpone($waiting, $waiting->waiting_for, self::RETRY_AFTER_FAILURE_SECONDS);
            }
        }
    }

    private function process(WaitingPush $waiting): void
    {
        $project = Project::withTrashed()
            ->with(['user', 'workspace.personalUser', 'githubInstallation'])
            ->find($waiting->project_id);
        $dropReason = $this->waitingPushes->dropReason($waiting, $project);

        if ($project === null || $dropReason !== null) {
            $this->waitingPushes->drop($waiting, $dropReason ?? WaitingPushDropReason::ProjectDeleted);

            return;
        }

        $refusal = $this->refusal($waiting, $project);

        if ($refusal !== null) {
            $this->skip($waiting, $project, $refusal);

            return;
        }

        if ($waiting->not_before?->isFuture() === true) {
            return;
        }

        // Before anything asks GitHub or counts as a rejected request: most runs find no room.
        if ($this->limits->activeDeploymentLimitReached($project) !== null) {
            if ($waiting->waiting_for !== WaitingPushReason::ActiveDeploymentLimit) {
                $this->waitingPushes->postpone($waiting, WaitingPushReason::ActiveDeploymentLimit, null);
            }

            return;
        }

        $this->start($waiting, $project);
    }

    private function start(WaitingPush $waiting, Project $project): void
    {
        $last = $this->waitingPushes->lastFollowingBranch($waiting);

        try {
            $this->branches->getCommitOnBranch($project, $waiting->branch, $waiting->commit_sha);

            if ($last?->commit_sha !== null
                && $this->ancestry->contains($project, $last->commit_sha, $waiting->commit_sha)
                && $this->isOnBranch($project, $waiting->branch, $last->commit_sha)) {
                $this->waitingPushes->drop($waiting, WaitingPushDropReason::AlreadyDeployed);

                return;
            }
        } catch (ValidationException) {
            $this->skip($waiting, $project, $this->refuse($project, PushDeployer::SKIP_COMMIT_NOT_ON_BRANCH,
                "Commit yang menunggu giliran sudah tidak ada di branch {$waiting->branch}, jadi push itu tidak di-deploy. Deploy manual kalau kamu ingin menjalankan isi branch yang sekarang."));

            return;
        } catch (HttpResponseException) {
            // The GitHub App lost the repository or its installation.
            $this->skip($waiting, $project, $this->refuse($project, PushDeployer::SKIP_REPOSITORY_ACCESS_REVOKED, PushDeployer::REPOSITORY_ACCESS_REVOKED_MESSAGE));

            return;
        }

        $outcome = $this->deployer->attempt($project, $waiting->toPushData(), new WaitingPushClaimData($waiting, $last?->id));

        match ($outcome->status) {
            PushDeployStatus::Waiting => $this->waitingPushes->postpone($waiting, $outcome->waitingFor ?? $waiting->waiting_for, $outcome->retryAfterSeconds),
            PushDeployStatus::Skipped => $this->skip($waiting, $project, $outcome),
            // Started removed the row with the deployment; Changed is decided again by the next run.
            PushDeployStatus::Started, PushDeployStatus::Changed => null,
        };
    }

    /**
     * GitHub still compares a commit that a force push took off the branch. A
     * deployment of such a commit does not make the push obsolete: the push
     * may be the one that took it back.
     */
    private function isOnBranch(Project $project, string $branch, string $commitSha): bool
    {
        try {
            $this->branches->getCommitOnBranch($project, $branch, $commitSha);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    /** Why the push is let go although nobody chose that, so people are told; null when nothing the database knows stops it. */
    private function refusal(WaitingPush $waiting, Project $project): ?PushDeployOutcomeData
    {
        return match (true) {
            $project->workspace_id !== $waiting->workspace_id => $this->refuse($project, PushDeployer::SKIP_PROJECT_MOVED,
                'Proyek ini dipindahkan ke workspace lain selama push terbarunya menunggu giliran, jadi push itu tidak di-deploy. Deploy manual sekarang.'),
            $project->status === ProjectStatus::Suspended => $this->refuse($project, PushDeployer::SKIP_PROJECT_SUSPENDED, PushDeployer::PROJECT_SUSPENDED_MESSAGE),
            $project->githubInstallation?->status !== GithubInstallationStatus::Active => $this->refuse($project, PushDeployer::SKIP_REPOSITORY_ACCESS_REVOKED, PushDeployer::REPOSITORY_ACCESS_REVOKED_MESSAGE),
            $waiting->expiresAt()->isPast() => $this->refuse($project, PushDeployer::SKIP_WAITING_PUSH_EXPIRED, sprintf(
                'Push terbaru sudah menunggu giliran selama %d jam, jadi tidak di-deploy lagi. Periksa deployment yang masih berjalan di workspace ini, lalu deploy manual.',
                WaitingPush::MAX_WAIT_HOURS,
            )),
            default => null,
        };
    }

    private function refuse(Project $project, string $reason, string $message): PushDeployOutcomeData
    {
        return PushDeployOutcomeData::skipped($this->deployer->actorFor($project), $reason, $message);
    }

    private function skip(WaitingPush $waiting, Project $project, PushDeployOutcomeData $outcome): void
    {
        $this->waitingPushes->release($waiting, fn () => $this->deployer->reportSkip(
            $project,
            $outcome->actor,
            $outcome->skipReason,
            $waiting->commit_sha,
            $outcome->skipMessage,
        ));
    }
}
