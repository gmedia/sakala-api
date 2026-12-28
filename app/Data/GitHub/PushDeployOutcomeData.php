<?php

declare(strict_types=1);

namespace App\Data\GitHub;

use App\Enums\PushDeployStatus;
use App\Enums\WaitingPushReason;
use App\Models\Deployment;
use App\Models\User;

/** What PushDeployer did with a push for one project. */
final readonly class PushDeployOutcomeData
{
    private function __construct(
        public PushDeployStatus $status,
        public ?Deployment $deployment = null,
        /** Set while Waiting. */
        public ?WaitingPushReason $waitingFor = null,
        /** Seconds until another try can succeed; null when that is not known. */
        public ?int $retryAfterSeconds = null,
        /** Who the skipped push would have deployed as, if anyone. */
        public ?User $actor = null,
        public string $skipReason = '',
        public string $skipMessage = '',
    ) {}

    public static function started(Deployment $deployment): self
    {
        return new self(PushDeployStatus::Started, deployment: $deployment);
    }

    public static function waiting(WaitingPushReason $reason, ?int $retryAfterSeconds = null): self
    {
        return new self(PushDeployStatus::Waiting, waitingFor: $reason, retryAfterSeconds: $retryAfterSeconds);
    }

    public static function skipped(?User $actor, string $reason, string $message): self
    {
        return new self(PushDeployStatus::Skipped, actor: $actor, skipReason: $reason, skipMessage: $message);
    }

    public static function changed(): self
    {
        return new self(PushDeployStatus::Changed);
    }
}
