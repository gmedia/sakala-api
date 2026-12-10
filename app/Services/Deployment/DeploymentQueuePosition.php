<?php

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Enums\DeploymentBuildMode;
use App\Enums\DeploymentStatus;
use App\Models\Deployment;

/**
 * Where a queued deployment stands in its node's build queue: 1 when no
 * other build of that node is ahead of it, 2 when one is, and so on. Ahead
 * means a deployment pinned to the same node, created earlier (ties broken
 * by ID, which is time ordered), that builds an image (not `reused`), is not
 * held for its project's inspection, and has not finished building: status
 * `queued`, `cloning`, `analyzing`, or `building`.
 *
 * It is an estimate, not a promise. The node takes commands oldest first
 * (PollAgentCommandsAction) but runs several at once
 * (`SAKALA_MAX_CONCURRENT_COMMANDS`) and builds `SAKALA_MAX_CONCURRENT_BUILDS`
 * of them at a time (1 by default), neither of which the API knows; a
 * deployment that reuses an image or is cancelled leaves the queue sooner.
 *
 * Only a deployment that is `queued`, pinned to a node, and not held for its
 * inspection has a position; DeploymentResource shows it only while
 * `queue_state` is `assigned`. A list counts every row in one query (load()).
 */
final class DeploymentQueuePosition
{
    /** Statuses of a deployment that waits for its node's build slot or holds it. */
    private const BEFORE_BUILT = [
        DeploymentStatus::Queued,
        DeploymentStatus::Cloning,
        DeploymentStatus::Analyzing,
        DeploymentStatus::Building,
    ];

    /** The position of one deployment: counted by load() before, else one query now (none when it is not queued). */
    public function of(Deployment $deployment): ?int
    {
        if (! $deployment->hasCountedQueuePosition()) {
            $this->load([$deployment]);
        }

        return $deployment->countedQueuePosition();
    }

    /**
     * Counts the position of every deployment given, in one query, and none
     * when no deployment is waiting.
     *
     * @param  iterable<Deployment>  $deployments
     */
    public function load(iterable $deployments): void
    {
        $waiting = [];

        foreach ($deployments as $deployment) {
            $deployment->rememberQueuePosition(null);

            if (self::waits($deployment)) {
                $waiting[] = $deployment;
            }
        }

        if ($waiting === []) {
            return;
        }

        $nodeIds = array_values(array_unique(array_map(static fn (Deployment $deployment): string => (string) $deployment->agent_node_id, $waiting)));
        $latest = max(array_map(static fn (Deployment $deployment) => $deployment->created_at, $waiting));

        // Served by `deployments (agent_node_id, status)`; a node's queue is short.
        $queue = Deployment::query()
            ->whereIn('agent_node_id', $nodeIds)
            ->whereIn('status', self::BEFORE_BUILT)
            ->where('build_mode', '!=', DeploymentBuildMode::Reused->value)
            ->whereNull('awaiting_inspection_until')
            ->where('created_at', '<=', $latest)
            ->get(['id', 'agent_node_id', 'created_at']);

        foreach ($waiting as $deployment) {
            $ahead = $queue->filter(static fn (Deployment $other): bool => $other->agent_node_id === $deployment->agent_node_id
                && self::isBefore($other, $deployment))->count();

            $deployment->rememberQueuePosition($ahead + 1);
        }
    }

    private static function waits(Deployment $deployment): bool
    {
        return $deployment->status === DeploymentStatus::Queued
            && $deployment->agent_node_id !== null
            && $deployment->awaiting_inspection_until === null
            && $deployment->created_at !== null;
    }

    private static function isBefore(Deployment $other, Deployment $deployment): bool
    {
        if ($other->id === $deployment->id) {
            return false;
        }

        if (! $other->created_at->equalTo($deployment->created_at)) {
            return $other->created_at->lessThan($deployment->created_at);
        }

        return strcmp((string) $other->id, (string) $deployment->id) < 0;
    }
}
