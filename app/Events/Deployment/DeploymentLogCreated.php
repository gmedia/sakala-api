<?php

declare(strict_types=1);

namespace App\Events\Deployment;

use App\Events\QueuedBroadcast;
use App\Models\DeploymentLog;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Queue\SerializesModels;

final class DeploymentLogCreated extends QueuedBroadcast
{
    use SerializesModels;

    /** A live log line this old is read from the log, not followed. */
    private const WORTHLESS_AFTER_SECONDS = 120;

    public function __construct(
        private readonly DeploymentLog $deploymentLog,
        private readonly int $realtimeSequence
    ) {
        parent::__construct();
    }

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

    protected function worthlessAfterSeconds(): int
    {
        return self::WORTHLESS_AFTER_SECONDS;
    }
}
