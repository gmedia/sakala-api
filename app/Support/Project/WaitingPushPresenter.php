<?php

declare(strict_types=1);

namespace App\Support\Project;

use App\Enums\ProjectStatus;
use App\Enums\WaitingPushReason;
use App\Models\Project;

/**
 * `waiting_push` of ProjectResource and the account export: the push that
 * deploys by itself once there is room. Null as well for one that no longer
 * will, which the next run of StartWaitingPushesAction removes: auto-deploy
 * was turned off, the branch changed, or the project moved or is suspended.
 */
final class WaitingPushPresenter
{
    /**
     * @return array{delivery_id: string, commit_sha: string, commit_message: string|null, branch: string, pushed_by: string|null, waiting_for: WaitingPushReason, waiting_since: string, expires_at: string}|null
     */
    public static function present(Project $project): ?array
    {
        $waiting = $project->loadMissing('waitingPush')->waitingPush;

        if ($waiting === null
            || ! $project->auto_deploy
            || $project->branch !== $waiting->branch
            || $project->workspace_id !== $waiting->workspace_id
            || $project->status === ProjectStatus::Suspended) {
            return null;
        }

        return [
            'delivery_id' => $waiting->delivery_id,
            'commit_sha' => $waiting->commit_sha,
            'commit_message' => $waiting->commit_message,
            'branch' => $waiting->branch,
            'pushed_by' => $waiting->pusher_name,
            'waiting_for' => $waiting->waiting_for,
            'waiting_since' => $waiting->waiting_since->toAtomString(),
            'expires_at' => $waiting->expiresAt()->toAtomString(),
        ];
    }
}
