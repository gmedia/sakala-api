<?php

declare(strict_types=1);

namespace App\Events\Deployment;

use App\Models\DeploymentEvent;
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
final class DeploymentEventCreated implements ShouldBroadcast, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        private readonly DeploymentEvent $deploymentEvent,
        private readonly int $realtimeSequence
    ) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("deployment.{$this->deploymentEvent->deployment_id}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'deployment.event.created';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return [
            'deployment_id' => $this->deploymentEvent->deployment_id,
            'sequence' => $this->realtimeSequence,
            'level' => $this->deploymentEvent->level->value,
            'type' => $this->deploymentEvent->type,
            'message' => $this->deploymentEvent->message,
            'occurred_at' => $this->deploymentEvent->occurred_at->toISOString(),
        ];
    }
}
