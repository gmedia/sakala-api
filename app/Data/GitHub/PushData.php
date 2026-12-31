<?php

declare(strict_types=1);

namespace App\Data\GitHub;

use App\Models\WaitingPush;
use Carbon\CarbonImmutable;

/** A verified push to a branch, as one project deploys it. */
final readonly class PushData
{
    private const IDEMPOTENCY_PREFIX = 'github-push:';

    public function __construct(
        /** X-GitHub-Delivery. */
        public string $deliveryId,
        public string $branch,
        /** The payload's `after`, 40 hexadecimal characters. */
        public string $commitSha,
        public ?string $commitMessage,
        /** GitHub name of the pusher. */
        public ?string $pusherName,
        /** The payload's `before`: the head this push replaced. */
        public ?string $beforeSha = null,
        /** `repository.pushed_at`: when GitHub received the push, in whole seconds. */
        public ?CarbonImmutable $pushedAt = null,
    ) {}

    /** One deployment per delivery and project, whether it starts at once or after waiting. */
    public function idempotencyKey(): string
    {
        return self::IDEMPOTENCY_PREFIX.$this->deliveryId;
    }

    /**
     * Whether this push came after the waiting one. GitHub does not deliver
     * in order, so its own time of the push decides; within one second,
     * `before` and `after` tell which push followed which. When neither can
     * tell, the one that arrived last counts as newer.
     */
    public function isNewerThan(WaitingPush $waiting): bool
    {
        if ($this->pushedAt !== null && $waiting->pushed_at !== null && ! $this->pushedAt->equalTo($waiting->pushed_at)) {
            return $this->pushedAt->greaterThan($waiting->pushed_at);
        }

        return $this->beforeSha === $waiting->commit_sha || $this->commitSha !== $waiting->before_sha;
    }
}
