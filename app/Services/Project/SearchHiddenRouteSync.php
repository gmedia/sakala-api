<?php

declare(strict_types=1);

namespace App\Services\Project;

use App\Enums\AgentAuthStatus;
use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\AgentNodeDesiredState;
use App\Models\AgentCommand;
use App\Models\AgentNode;
use App\Models\Project;
use App\Services\Agent\AgentCommandPayloadMaterializer;
use App\Services\Runtime\PilotRuntimeLimitService;
use App\Services\Runtime\ProjectWorkloadService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Tells the node that keeps a project's route whether search engines are asked
 * to leave the site out (`projects.search_hidden`), with
 * UpdateProjectSearchHidden, so a change applies without a deployment, also
 * to a sleeping project and to a site served as files.
 *
 * Like CustomDomainRouteSync, the value is read when the node polls, so one
 * pending command per project is enough, and every command that writes the
 * route carries it too: without a route there is nothing to send.
 */
final class SearchHiddenRouteSync
{
    /** Times a failed update is sent again: the router may refuse a reload for a reason of its own. */
    public const MAX_RETRIES = 5;

    /** Seconds before a failed update is sent again. */
    public const RETRY_DELAY_SECONDS = 60;

    /**
     * Seconds between two updates of one node when many are sent at once. The
     * node polls its oldest commands ten at a time, so a pile of them would
     * keep wakes and deployments waiting.
     */
    public const BULK_SPACING_SECONDS = 10;

    /** Result `status` of a node that keeps no route for the project. */
    private const NO_ROUTE_STATUS = 'no_route';

    /** `request_context.attempt` of an update. */
    private const ATTEMPT_KEY = 'attempt';

    public function __construct(
        private readonly ProjectWorkloadService $workloads,
        private readonly PilotRuntimeLimitService $limits,
    ) {}

    /**
     * Whether the option works for the project: the node that keeps or is
     * getting its workload has the capability or, without one, a node it may
     * be placed on does.
     */
    public function supported(Project $project): bool
    {
        $nodeId = $this->routeNodeId($project);

        if ($nodeId !== null) {
            return AgentNode::query()->find($nodeId)?->hasCapability(AgentCommandType::SEARCH_HIDDEN_CAPABILITY) === true;
        }

        $region = $this->limits->regionFor($project);

        return AgentNode::query()
            ->where('auth_status', AgentAuthStatus::Active)
            ->where('desired_state', AgentNodeDesiredState::Active)
            ->get()
            ->contains(static fn (AgentNode $node): bool => ($region === null || $node->effectiveRegion() === $region)
                && $node->hasCapability(AgentCommandType::SEARCH_HIDDEN_CAPABILITY));
    }

    /** The node that keeps or is getting the project's route, when it can be told. */
    public function updatableNode(Project $project): ?AgentNode
    {
        $nodeId = $this->routeNodeId($project);
        $node = $nodeId === null ? null : AgentNode::query()->find($nodeId);

        return $node?->hasCapability(AgentCommandType::SEARCH_HIDDEN_CAPABILITY) === true ? $node : null;
    }

    /**
     * Sends UpdateProjectSearchHidden to the node that keeps the project's
     * route. A deployment in progress counts too: its command may already
     * carry the old value, and the agent runs the update after it.
     */
    public function sync(Project $project, int $attempt = 1, int $delaySeconds = 0): ?AgentCommand
    {
        $node = $this->updatableNode($project);

        if ($node === null) {
            return null;
        }

        $availableAt = now()->addSeconds($delaySeconds);
        $pending = AgentCommand::query()
            ->where('project_id', $project->id)
            ->where('agent_node_id', $node->id)
            ->where('type', AgentCommandType::UpdateProjectSearchHidden)
            ->where('status', AgentCommandStatus::Pending)
            ->first();

        if ($pending !== null) {
            // One that waits its turn, or for a retry, does not hold up a
            // change made now, which gets all its own retries.
            if ($pending->available_at->greaterThan($availableAt)) {
                $pending->update(['available_at' => $availableAt, 'request_context' => [self::ATTEMPT_KEY => $attempt]]);
            }

            return null;
        }

        return AgentCommand::query()->create([
            'project_id' => $project->id,
            // The update is for the project's route, whichever deployment it serves.
            'deployment_id' => null,
            'agent_node_id' => $node->id,
            'type' => AgentCommandType::UpdateProjectSearchHidden,
            'status' => AgentCommandStatus::Pending,
            // What was asked for; the node gets the value as it is when it polls.
            'payload' => [AgentCommandPayloadMaterializer::SEARCH_HIDDEN_KEY => $project->search_hidden],
            'request_context' => [self::ATTEMPT_KEY => $attempt],
            'idempotency_key' => "project-search-hidden:{$project->id}:".Str::uuid()->toString(),
            'available_at' => $availableAt,
        ]);
    }

    /**
     * The node wrote the route. A change made between its poll and its claim
     * found this command still pending and sent nothing, so when the value it
     * wrote is no longer the project's, the update is sent again.
     *
     * @param  array<string, mixed>|null  $result
     */
    public function completed(AgentCommand $command, ?array $result): void
    {
        $written = $result[AgentCommandPayloadMaterializer::SEARCH_HIDDEN_KEY] ?? null;

        if (! is_bool($written) || ($result['status'] ?? null) === self::NO_ROUTE_STATUS || $command->project_id === null) {
            return;
        }

        $project = Project::query()->find($command->project_id);

        if ($project !== null && $project->search_hidden !== $written) {
            $this->sync($project);
        }
    }

    /** The node of the deployment in progress, else of the workload the project keeps. */
    private function routeNodeId(Project $project): ?string
    {
        $deploying = AgentCommand::query()
            ->where('project_id', $project->id)
            ->where('type', AgentCommandType::DeployProject)
            ->open()
            ->whereNotNull('agent_node_id')
            ->latest()
            ->first();

        return ($deploying ?? $this->workloads->retainedWorkload($project))?->agent_node_id;
    }

    /** The node could not write the route: sent again a minute later, up to MAX_RETRIES times, then logged for the operator. */
    public function failed(AgentCommand $command, string $errorCode): void
    {
        $project = $command->project_id === null ? null : Project::query()->find($command->project_id);

        if ($project === null) {
            return;
        }

        $attempt = (int) ($command->request_context[self::ATTEMPT_KEY] ?? 1);

        if ($attempt <= self::MAX_RETRIES) {
            $this->sync($project, $attempt + 1, self::RETRY_DELAY_SECONDS);

            return;
        }

        Log::error('A node could not change whether a project is hidden from search engines.', [
            'project_id' => $project->id,
            'command_id' => $command->id,
            'agent_node_id' => $command->agent_node_id,
            'error_code' => $errorCode,
            'error_message' => $command->error_message,
        ]);
    }
}
