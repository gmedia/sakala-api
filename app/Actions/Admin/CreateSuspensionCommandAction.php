<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Enums\SleepPage;
use App\Models\AgentCommand;
use App\Models\Deployment;
use App\Models\User;

/**
 * The command that takes a suspended project's deployment offline: a
 * SleepProject with the "unavailable" page, which keeps the container for an
 * unsuspend to wake, or, for a deployment the node serves as files
 * (ServingMode::Files), a StopProject marked as a suspension
 * (AgentCommand::SUSPENSION_STOP_SOURCE). The node refuses to sleep such a
 * site (`static_files_never_sleep`), so only a stop removes its route; the
 * router then answers 404 for it, and an unsuspend finds nothing to wake, so
 * the owner deploys again.
 */
final class CreateSuspensionCommandAction
{
    public function __construct(
        private readonly CreateSleepProjectCommandAction $createSleep,
        private readonly CreateStopProjectCommandAction $createStop,
    ) {}

    /**
     * @param  array<string, mixed>|null  $responseContext
     */
    public function handle(
        Deployment $deployment,
        ?User $user = null,
        ?string $reason = null,
        ?string $idempotencyKey = null,
        ?array $responseContext = null,
    ): AgentCommand {
        if ($deployment->servesFiles()) {
            return $this->createStop->handle(
                deployment: $deployment,
                user: $user,
                reason: $reason,
                idempotencyKey: $idempotencyKey,
                responseContext: $responseContext,
                source: AgentCommand::SUSPENSION_STOP_SOURCE,
            );
        }

        return $this->createSleep->handle(
            deployment: $deployment,
            user: $user,
            reason: $reason,
            idempotencyKey: $idempotencyKey,
            responseContext: $responseContext,
            page: SleepPage::Unavailable,
        );
    }
}
