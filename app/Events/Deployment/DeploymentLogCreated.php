<?php

declare(strict_types=1);

namespace App\Events\Deployment;

use App\Models\DeploymentLog;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Broadcast once the transaction that wrote it commits. What it announces is
 * already stored and readable through the API, so a queue that cannot take
 * the broadcast is reported and never fails the deployment write or the
 * agent's report, nor stops the commit's other callbacks (notifications,
 * Learn checks) from running.
 */
final class DeploymentLogCreated implements ShouldBroadcast, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        private readonly DeploymentLog $deploymentLog,
        private readonly int $realtimeSequence
    ) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("deployment.{$this->deploymentLog->deployment_id}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'deployment.log.created';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return [
            'deployment_id' => $this->deploymentLog->deployment_id,
            // Orders every realtime event of the deployment.
            'sequence' => $this->realtimeSequence,
            // The log's own position, equal to `sequence` in GET .../logs, so a
            // client can dedupe a broadcast against what it already fetched.
            'log_sequence' => $this->deploymentLog->sequence,
            'stream' => $this->deploymentLog->stream->value,
            // The worker process or `job`; null for build, release, and web.
            'process' => $this->deploymentLog->process,
            'message' => $this->deploymentLog->message,
            'recorded_at' => $this->deploymentLog->recorded_at->toISOString(),
        ];
    }
}
