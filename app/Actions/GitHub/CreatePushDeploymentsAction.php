<?php

declare(strict_types=1);

namespace App\Actions\GitHub;

use App\Data\GitHub\PushData;
use App\Data\GitHub\SkippedPushData;
use App\Enums\DeploymentStatus;
use App\Enums\GithubInstallationStatus;
use App\Enums\PushDeployStatus;
use App\Enums\PushSkipReason;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\Project;
use App\Services\Deployment\WaitingPushes;
use App\Services\GitHub\PushDeployer;
use App\Support\GitHub\CommitMessage;
use App\Support\GitHub\PushChangedPaths;
use App\Support\Project\MonorepoPathOwnership;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * Turns a verified GitHub push into deployments for the projects that opted
 * in. The delivery ID is the idempotency key, on top of the delivery record the
 * webhook controller already holds, so a redelivery creates nothing new. A push
 * never bypasses a limit: one over the limit of deployments at the same time or
 * of builds per hour waits for its turn (WaitingPushes), and one that needs a
 * person, on a suspended project for example, is skipped, audited, and reported
 * to the workspace's owners and members.
 *
 * In a monorepo, a push deploys only the projects it concerns: one with a
 * changed file in its root directory, or in no project's folder (a shared
 * file). Any doubt deploys: a payload that may not list every file, a project
 * without a root directory, or one whose last deployment did not ship. Such a
 * skipped push is audited as `project.push_skipped`, shown in the project's
 * history, and notifies no one.
 *
 * A project whose auto-deploy is paused after a rollback is loaded too: a push
 * that would deploy it is recorded the same way with `auto_deploy_paused`
 * instead, so nothing is lost while the rollback holds.
 */
final class CreatePushDeploymentsAction
{
    private const NO_COMMIT = '0000000000000000000000000000000000000000';

    public function __construct(
        private readonly PushDeployer $deployer,
        private readonly WaitingPushes $waitingPushes,
    ) {}

    /** @param array<string, mixed> $payload */
    public function handle(array $payload, string $deliveryId): void
    {
        $branch = $this->branch($payload);
        $commit = $this->commitSha($payload['after'] ?? null);
        $repository = $payload['repository'] ?? null;
        $installation = $payload['installation'] ?? null;

        if ($branch === null
            || ($payload['deleted'] ?? false) === true
            || $commit === null
            || ! is_array($repository) || ! is_int($repository['id'] ?? null)
            || ! is_array($installation) || ! is_int($installation['id'] ?? null)) {
            return;
        }

        $headCommit = is_array($payload['head_commit'] ?? null) ? $payload['head_commit'] : [];
        $message = is_string($headCommit['message'] ?? null) ? $headCommit['message'] : null;

        $projects = Project::query()
            ->with(['user', 'workspace', 'workspace.personalUser', 'githubInstallation'])
            ->where(fn ($query) => $query->where('auto_deploy', true)->orWhereNotNull('auto_deploy_paused_at'))
            ->where('github_repository_id', $repository['id'])
            ->where('branch', $branch)
            ->whereHas('githubInstallation', function ($query) use ($installation): void {
                $query->where('github_installation_id', $installation['id'])
                    ->where('status', GithubInstallationStatus::Active);
            })
            // Every webhook locks workspaces and projects in the same order.
            ->orderBy('workspace_id')
            ->orderBy('id')
            ->get();

        $changes = PushChangedPaths::fromPayload($payload);
        $pushedAt = $repository['pushed_at'] ?? null;
        $push = new PushData(
            deliveryId: $deliveryId,
            branch: $branch,
            commitSha: $commit,
            commitMessage: CommitMessage::subject($message),
            pusherName: $this->pusherName($payload),
            beforeSha: $this->commitSha($payload['before'] ?? null),
            pushedAt: is_int($pushedAt) ? CarbonImmutable::createFromTimestampUTC($pushedAt) : null,
        );
        $ownership = $changes === null ? [] : $this->ownershipByWorkspace($projects, $repository['id'], $branch);

        foreach ($projects as $project) {
            $baseline = $changes === null
                ? null
                : $this->baselineIfUnconcerned($project, $ownership[$project->workspace_id] ?? null, $changes, $branch);

            if ($changes !== null && $baseline !== null) {
                $this->recordSkippedPush($project, SkippedPushData::fromPush(
                    deliveryId: $deliveryId,
                    reason: PushSkipReason::NoChangesInRootDirectory,
                    commitSha: $commit,
                    commitMessage: CommitMessage::subject($message),
                    branch: $branch,
                    rootDirectory: MonorepoPathOwnership::normalize($project->root_directory),
                    changedPaths: $changes->paths,
                    afterDeploymentId: $baseline->id,
                ));

                continue;
            }

            if ($project->isAutoDeployPaused()) {
                $this->recordSkippedPush($project, SkippedPushData::fromPush(
                    deliveryId: $deliveryId,
                    reason: PushSkipReason::AutoDeployPaused,
                    commitSha: $commit,
                    commitMessage: CommitMessage::subject($message),
                    branch: $branch,
                    rootDirectory: MonorepoPathOwnership::normalize($project->root_directory),
                    changedPaths: $changes === null ? [] : $changes->paths,
                    // A pause always follows a rollback deployment, so there is one.
                    afterDeploymentId: (string) ($project->latestDeployment()->value('id') ?? $project->auto_deploy_paused_by_deployment_id),
                ));

                continue;
            }

            $this->deploy($project, $push);
        }
    }

    /**
     * Who pushed, as GitHub names them: `pusher.name`, else `sender.login`,
     * trimmed and bounded like the column; null without either.
     *
     * @param  array<string, mixed>  $payload
     */
    private function pusherName(array $payload): ?string
    {
        $pusher = is_array($payload['pusher'] ?? null) ? $payload['pusher'] : [];
        $sender = is_array($payload['sender'] ?? null) ? $payload['sender'] : [];

        foreach ([$pusher['name'] ?? null, $sender['login'] ?? null] as $candidate) {
            $name = is_string($candidate) ? trim($candidate) : '';

            if ($name !== '') {
                return mb_substr($name, 0, Deployment::MAX_TRIGGERED_BY_NAME_LENGTH);
            }
        }

        return null;
    }

    /**
     * Folder ownership per workspace, from every project of that workspace on
     * this repository and branch, auto-deploy or not: a folder belongs to its
     * project even while that project deploys by hand. Projects of other
     * workspaces never change what a push deploys here.
     *
     * @param  Collection<int, Project>  $candidates
     * @return array<string, MonorepoPathOwnership>
     */
    private function ownershipByWorkspace(Collection $candidates, int $repositoryId, string $branch): array
    {
        $workspaceIds = $candidates
            ->filter(fn (Project $project): bool => MonorepoPathOwnership::normalize($project->root_directory) !== '')
            ->pluck('workspace_id')
            ->filter()
            ->unique()
            ->values();

        if ($workspaceIds->isEmpty()) {
            return [];
        }

        return Project::query()
            ->whereIn('workspace_id', $workspaceIds)
            ->where('github_repository_id', $repositoryId)
            ->where('branch', $branch)
            ->get(['workspace_id', 'root_directory'])
            ->groupBy('workspace_id')
            ->map(fn (Collection $group): MonorepoPathOwnership => new MonorepoPathOwnership(
                $group->pluck('root_directory')->all(),
            ))
            ->all();
    }

    /**
     * The deployment a skipped push follows, when the push concerns nothing in
     * the project; null when the project must deploy. It deploys when it has
     * no root directory, when a changed path is in its folder or shared, and
     * whenever its running version may lack an earlier change: no successful
     * deployment yet, the latest deployment failed, was cancelled, is of
     * another branch, or runs a pinned commit (a rollback, a chosen commit, or
     * a redeploy of either: it may run an older commit), a push still waits,
     * or one was skipped, held by a paused auto-deploy, or cancelled while it
     * waited since then.
     */
    private function baselineIfUnconcerned(Project $project, ?MonorepoPathOwnership $ownership, PushChangedPaths $changes, string $branch): ?Deployment
    {
        if ($ownership === null
            || MonorepoPathOwnership::normalize($project->root_directory) === ''
            || $ownership->relevantTo($project->root_directory, $changes->paths) !== []) {
            return null;
        }

        $latest = $project->latestDeployment()->first();

        if ($latest === null
            || $latest->branch !== $branch
            || $latest->runsPinnedCommit()
            || $project->waitingPush()->exists()
            || in_array($latest->status, [DeploymentStatus::Failed, DeploymentStatus::Cancelled], true)) {
            return null;
        }

        $hasShipped = $latest->status === DeploymentStatus::Succeeded
            || $project->deployments()->where('status', DeploymentStatus::Succeeded)->exists();

        $missedPush = AuditEvent::query()
            ->where('subject_type', Project::class)
            ->where('subject_id', $project->id)
            ->where('created_at', '>=', $latest->created_at)
            ->where(fn ($query) => $query
                ->whereIn('action', [PushDeployer::AUTO_DEPLOY_SKIPPED_ACTION, WaitingPushes::AUDIT_CANCELLED])
                ->orWhere(fn ($held) => $held
                    ->where('action', SkippedPushData::AUDIT_ACTION)
                    ->where('metadata->reason', PushSkipReason::AutoDeployPaused->value)))
            ->exists();

        return $hasShipped && ! $missedPush ? $latest : null;
    }

    /**
     * Only an audit event, inside the webhook's transaction: the delivery
     * record makes a redelivery a no-op, so it is written once per delivery
     * and project. No notification, no email.
     */
    private function recordSkippedPush(Project $project, SkippedPushData $skip): void
    {
        AuditEvent::create([
            'actor_type' => 'github_app',
            'action' => SkippedPushData::AUDIT_ACTION,
            'subject_type' => Project::class,
            'subject_id' => $project->id,
            'metadata' => $skip->toMetadata(),
        ]);
    }

    /** Deploys the push now, keeps it waiting for a slot, or tells people why it is not deployed. */
    private function deploy(Project $project, PushData $push): void
    {
        $outcome = $this->deployer->attempt($project, $push);

        if ($outcome->waitingFor !== null) {
            $this->waitingPushes->keep($project, $push, $outcome->waitingFor, $outcome->retryAfterSeconds);

            return;
        }

        if ($outcome->status === PushDeployStatus::Skipped) {
            $this->deployer->reportSkip($project, $outcome->actor, $outcome->skipReason, $push->commitSha, $outcome->skipMessage);
        }

        $this->waitingPushes->dropOlderThan($project, $push);
    }

    /** A commit of the payload; null for GitHub's all-zero "no commit" and anything that is no SHA. */
    private function commitSha(mixed $value): ?string
    {
        return is_string($value) && $value !== self::NO_COMMIT && preg_match('/^[0-9a-f]{40}$/', $value) === 1 ? $value : null;
    }

    /** @param array<string, mixed> $payload */
    private function branch(array $payload): ?string
    {
        $ref = $payload['ref'] ?? null;

        return is_string($ref) && str_starts_with($ref, 'refs/heads/')
            ? substr($ref, strlen('refs/heads/'))
            : null;
    }
}
