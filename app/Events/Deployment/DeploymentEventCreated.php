<?php

declare(strict_types=1);

namespace App\Events\Deployment;

use App\Events\QueuedBroadcast;
use App\Models\DeploymentEvent;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Queue\SerializesModels;

final class DeploymentEventCreated extends QueuedBroadcast
{
    use SerializesModels;

    public function __construct(
        private readonly DeploymentEvent $deploymentEvent,
        private readonly int $realtimeSequence
    ) {
        parent::__construct();
    }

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
