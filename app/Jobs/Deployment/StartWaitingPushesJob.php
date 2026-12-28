<?php

declare(strict_types=1);

namespace App\Jobs\Deployment;

use App\Actions\Deployment\StartWaitingPushesAction;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Queued once a deployment of the workspace ended, once a push began to wait
 * in it, and every minute while one waits. Asks GitHub, so it never runs in
 * the request that queued it. Several queued for one workspace become one.
 */
final class StartWaitingPushesJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** The minute sweep tries again whatever a failed run left waiting. */
    public int $tries = 1;

    /** Seconds the unique lock outlives a job that was lost before it ran. */
    public int $uniqueFor = 120;

    public function __construct(
        public readonly string $workspaceId,
    ) {}

    public function uniqueId(): string
    {
        return $this->workspaceId;
    }

    public function handle(StartWaitingPushesAction $action): void
    {
        $action->handle($this->workspaceId);
    }
}
