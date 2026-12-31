<?php

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Data\Deployment\WaitingPushClaimData;
use App\Data\GitHub\PushData;
use App\Data\GitHub\SkippedPushData;
use App\Enums\PushSkipReason;
use App\Enums\WaitingPushDropReason;
use App\Enums\WaitingPushReason;
use App\Exceptions\Deployment\WaitingPushChangedException;
use App\Exceptions\Deployment\WaitingPushGoneException;
use App\Jobs\Deployment\StartWaitingPushesJob;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use App\Models\WaitingPush;
use App\Services\Runtime\ContainerSlotLock;
use App\Support\Project\MonorepoPathOwnership;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The waiting push of a project: the only place that writes, removes, and
 * audits one. Every change holds the project row lock, which creating a
 * deployment holds too, so a push that was cancelled or replaced never
 * starts, and one that started is never cancelled. Lock order: workspace,
 * class, project, waiting push.
 *
 * Whether and when a push starts is decided by StartWaitingPushesAction.
 */
final class WaitingPushes
{
    /** Audit action of a push that began to wait, or took the place of an older one. */
    public const AUDIT_WAITING = 'project.push_waiting';

    public const AUDIT_STARTED = 'project.waiting_push_started';

    public const AUDIT_CANCELLED = 'project.waiting_push_cancelled';

    /** Audit action of a push let go without telling anyone (WaitingPushDropReason). */
    public const AUDIT_DROPPED = 'project.waiting_push_dropped';

    private const GITHUB_ACTOR = 'github_app';

    private const SYSTEM_ACTOR = 'system';

    /** `actor_id` of what the queue decides by itself. */
    private const SYSTEM_ACTOR_ID = 'waiting-pushes';

    public function __construct(
        private readonly ContainerSlotLock $slotLock,
    ) {}

    /**
     * Keeps a push that is over a limit, in place of an older one. A push
     * older than the one that waits (GitHub does not deliver in order) is let
     * go instead. The project keeps its place in the queue.
     */
    public function keep(Project $project, PushData $push, WaitingPushReason $reason, ?int $retryAfterSeconds): void
    {
        DB::transaction(function () use ($project, $push, $reason, $retryAfterSeconds): void {
            // The webhook's transaction goes on to other projects and locks
            // their workspace, so this takes the workspace first as well.
            $this->slotLock->lock($project->workspace_id);
            $locked = Project::query()->whereKey($project->id)->lockForUpdate()->first();

            if ($locked === null || $locked->workspace_id === null) {
                return;
            }

            $waiting = $this->lockRow($locked);

            if ($waiting !== null && ! $push->isNewerThan($waiting)) {
                $this->audit(self::AUDIT_DROPPED, $locked->id, $push, ['reason' => WaitingPushDropReason::SupersededByPush->value]);

                return;
            }

            $replacedCommit = $waiting?->commit_sha;
            $now = CarbonImmutable::now();
            $waiting ??= new WaitingPush(['project_id' => $locked->id, 'waiting_since' => $now]);
            $waiting->fill([
                'workspace_id' => $locked->workspace_id,
                'delivery_id' => $push->deliveryId,
                'branch' => $push->branch,
                'commit_sha' => $push->commitSha,
                'commit_message' => $push->commitMessage,
                'pusher_name' => $push->pusherName,
                'before_sha' => $push->beforeSha,
                'pushed_at' => $push->pushedAt,
                'waiting_for' => $reason,
                'received_at' => $now,
                'not_before' => $retryAfterSeconds === null ? null : $now->addSeconds($retryAfterSeconds),
            ])->save();

            $this->audit(self::AUDIT_WAITING, $locked->id, $push, [
                'reason' => $reason->value,
                'replaced_commit_sha' => $replacedCommit,
            ]);

            // The deployment that held the slot may have ended just before this row existed.
            $this->startAfterCommit($locked->workspace_id);
        });
    }

    /** A push of the project deployed or was reported as skipped: an older one that waits is no longer wanted. */
    public function dropOlderThan(Project $project, PushData $push): void
    {
        $waiting = WaitingPush::query()->where('project_id', $project->id)->first();

        if ($waiting !== null && $push->isNewerThan($waiting)) {
            $this->drop($waiting, WaitingPushDropReason::SupersededByPush);
        }
    }

    public function drop(WaitingPush $waiting, WaitingPushDropReason $reason): void
    {
        $this->release($waiting, fn () => $this->auditDropped($waiting, $reason));
    }

    /** Under the project row lock of the caller, which is deleting the project. */
    public function dropDeleted(Project $lockedProject): void
    {
        $waiting = $this->lockRow($lockedProject);

        if ($waiting !== null) {
            $waiting->delete();
            $this->auditDropped($waiting, WaitingPushDropReason::ProjectDeleted);
        }
    }

    /**
     * Someone does not want the push deployed after all.
     *
     * @throws WaitingPushGoneException when that push does not wait any more
     */
    public function cancel(Project $project, string $deliveryId, User $user): void
    {
        $waiting = WaitingPush::query()->where('project_id', $project->id)->where('delivery_id', $deliveryId)->first();
        $cancelled = $waiting !== null && $this->release($waiting, fn () => $this->audit(
            self::AUDIT_CANCELLED,
            $project->id,
            $waiting->toPushData(),
            user: $user,
        ));

        if (! $cancelled) {
            throw new WaitingPushGoneException;
        }
    }

    /** Tries again later: a limit is still reached, or GitHub did not answer. */
    public function postpone(WaitingPush $waiting, WaitingPushReason $reason, ?int $retryAfterSeconds): void
    {
        WaitingPush::query()
            ->whereKey($waiting->id)
            ->where('delivery_id', $waiting->delivery_id)
            ->update([
                'waiting_for' => $reason,
                'not_before' => $retryAfterSeconds === null ? null : CarbonImmutable::now()->addSeconds($retryAfterSeconds),
            ]);
    }

    /**
     * Removes the push if it still waits, and runs `$record` in the same
     * transaction. False when it started, was replaced, or was removed.
     *
     * @param  Closure(): void  $record
     */
    public function release(WaitingPush $waiting, Closure $record): bool
    {
        return DB::transaction(function () use ($waiting, $record): bool {
            // As in keep(): the caller's transaction may lock the workspace later.
            $this->slotLock->lock(Project::withTrashed()->whereKey($waiting->project_id)->value('workspace_id'));
            $project = Project::withTrashed()->whereKey($waiting->project_id)->lockForUpdate()->first();
            $locked = $project === null ? null : $this->lockRow($project);

            if ($locked === null || $locked->delivery_id !== $waiting->delivery_id) {
                return false;
            }

            $locked->delete();
            $record();

            return true;
        });
    }

    /**
     * Why the project no longer wants the push, for reasons nobody needs to
     * be told about; null while it does.
     */
    public function dropReason(WaitingPush $waiting, ?Project $project): ?WaitingPushDropReason
    {
        return match (true) {
            $project === null || $project->trashed() => WaitingPushDropReason::ProjectDeleted,
            ! $project->auto_deploy => WaitingPushDropReason::AutoDeployOff,
            $project->branch !== $waiting->branch => WaitingPushDropReason::BranchChanged,
            default => null,
        };
    }

    /**
     * The newest deployment of the push's branch that followed the branch.
     * One of a chosen commit says nothing about how far the project got.
     */
    public function lastFollowingBranch(WaitingPush $waiting): ?Deployment
    {
        return Deployment::query()
            ->where('project_id', $waiting->project_id)
            ->where('branch', $waiting->branch)
            ->followingBranch()
            ->orderByDesc('sequence')
            ->first();
    }

    /**
     * Under the project row lock, before the deployment of a waiting push is
     * created: everything the checks were based on must still hold.
     *
     * @throws WaitingPushChangedException
     */
    public function ensureClaimable(Project $lockedProject, WaitingPushClaimData $claim): void
    {
        $waiting = $this->lockRow($lockedProject);

        if ($waiting === null
            || $waiting->delivery_id !== $claim->push->delivery_id
            || $this->dropReason($waiting, $lockedProject) !== null
            || $this->lastFollowingBranch($waiting)?->id !== $claim->comparedDeploymentId) {
            throw new WaitingPushChangedException;
        }
    }

    /**
     * Under the project row lock, right after a deployment was created: the
     * waiting push started with it, or is no longer wanted because someone
     * chose a commit or the deployment has the same one. Any other
     * deployment leaves it: whether that one already contains the pushed
     * commit takes GitHub to tell (StartWaitingPushesAction).
     */
    public function settleAfterDeployment(Project $lockedProject, Deployment $deployment): void
    {
        $waiting = $this->lockRow($lockedProject);

        if ($waiting === null) {
            return;
        }

        $push = $waiting->toPushData();

        if ($deployment->idempotency_key === $push->idempotencyKey()) {
            $waiting->delete();
            $this->audit(self::AUDIT_STARTED, $lockedProject->id, $push, ['deployment_id' => $deployment->id]);

            return;
        }

        if (! $deployment->runsPinnedCommit()) {
            if ($deployment->commit_sha === $waiting->commit_sha) {
                $waiting->delete();
                $this->auditDropped($waiting, WaitingPushDropReason::AlreadyDeployed);
            }

            return;
        }

        $waiting->delete();

        if ($lockedProject->isAutoDeployPaused()) {
            $this->auditHeld($lockedProject, $deployment, $push);
        } else {
            $this->auditDropped($waiting, WaitingPushDropReason::CommitChosen);
        }
    }

    /**
     * Queues a look at the workspace's waiting pushes once the caller's
     * transaction commits, when there are any then. A queue that cannot be
     * reached must not fail what was just committed: the minute sweep
     * (StartWaitingPushesCommand) comes by.
     */
    public function startAfterCommit(?string $workspaceId): void
    {
        if ($workspaceId === null) {
            return;
        }

        DB::afterCommit(static fn () => rescue(static function () use ($workspaceId): void {
            if (WaitingPush::query()->where('workspace_id', $workspaceId)->exists()) {
                StartWaitingPushesJob::dispatch($workspaceId);
            }
        }));
    }

    private function lockRow(Project $lockedProject): ?WaitingPush
    {
        return WaitingPush::query()->where('project_id', $lockedProject->id)->lockForUpdate()->first();
    }

    private function auditDropped(WaitingPush $waiting, WaitingPushDropReason $reason): void
    {
        $this->audit(self::AUDIT_DROPPED, $waiting->project_id, $waiting->toPushData(), ['reason' => $reason->value]);
    }

    /** A rollback paused auto-deploy: the push is held like one that arrives during the pause, and counts with them. */
    private function auditHeld(Project $lockedProject, Deployment $rollback, PushData $push): void
    {
        AuditEvent::create([
            'actor_type' => self::GITHUB_ACTOR,
            'action' => SkippedPushData::AUDIT_ACTION,
            'subject_type' => Project::class,
            'subject_id' => $lockedProject->id,
            'metadata' => SkippedPushData::fromPush(
                deliveryId: $push->deliveryId,
                reason: PushSkipReason::AutoDeployPaused,
                commitSha: $push->commitSha,
                commitMessage: $push->commitMessage,
                branch: $push->branch,
                rootDirectory: MonorepoPathOwnership::normalize($lockedProject->root_directory),
                changedPaths: [],
                afterDeploymentId: $rollback->id,
            )->toMetadata(),
        ]);
    }

    /** @param array<string, string|null> $metadata */
    private function audit(string $action, string $projectId, PushData $push, array $metadata = [], ?User $user = null): void
    {
        [$actorType, $actorId] = match (true) {
            $user !== null => [User::class, (string) $user->id],
            $action === self::AUDIT_WAITING => [self::GITHUB_ACTOR, null],
            default => [self::SYSTEM_ACTOR, self::SYSTEM_ACTOR_ID],
        };

        AuditEvent::create([
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'action' => $action,
            'subject_type' => Project::class,
            'subject_id' => $projectId,
            'metadata' => [
                'delivery_id' => $push->deliveryId,
                'branch' => $push->branch,
                'commit_sha' => $push->commitSha,
                ...$metadata,
            ],
        ]);
    }
}
