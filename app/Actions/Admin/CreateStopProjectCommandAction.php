<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Models\AgentCommand;
use App\Models\Deployment;
use App\Models\User;
use Illuminate\Support\Str;

final class CreateStopProjectCommandAction
{
    /**
     * Create a StopProject command pinned to the node that runs the
     * deployment. When an idempotency key is given the call is safe to
     * repeat: an existing command with that key is returned untouched.
     *
     * Pass `$removeImages` only when the project is deleted: the agent then
     * also removes every image of the project once the container is gone.
     * Every other stop keeps the images, so the payload stays empty.
     *
     * `$source` is stored as `request_context.source` only when given; a
     * suspension passes AgentCommand::SUSPENSION_STOP_SOURCE.
     *
     * @param  array<string, mixed>  $responseContext
     */
    public function handle(
        Deployment $deployment,
        ?User $user = null,
        ?string $reason = null,
        ?string $idempotencyKey = null,
        ?array $responseContext = null,
        bool $removeImages = false,
        ?string $source = null,
    ): AgentCommand {
        if ($deployment->agent_node_id === null) {
            throw new \RuntimeException(
                'Deployment must have an agent node before creating a stop command.',
            );
        }

        if ($idempotencyKey !== null) {
            $existing = AgentCommand::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null) {
                return $existing;
            }
        }

        return AgentCommand::create([
            'project_id' => $deployment->project_id,
            'deployment_id' => $deployment->id,
            'agent_node_id' => $deployment->agent_node_id,
            'type' => AgentCommandType::StopProject,
            'status' => AgentCommandStatus::Pending,
            'payload' => $removeImages ? ['remove_images' => true] : [],

            'request_context' => [
                'reason' => $reason,
                'actor_type' => $user !== null ? User::class : null,
                'actor_id' => $user?->id !== null
                    ? (string) $user->id
                    : null,
                ...($source !== null ? ['source' => $source] : []),
            ],

            'response_context' => $responseContext,

            'idempotency_key' => $idempotencyKey
                ?? Str::uuid()->toString(),

            'available_at' => now(),
        ]);
    }
}
