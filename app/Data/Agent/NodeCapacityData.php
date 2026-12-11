<?php

declare(strict_types=1);

namespace App\Data\Agent;

use Carbon\CarbonImmutable;

/**
 * What a node had free at its last heartbeat: `metadata.resources` CPU,
 * memory, and disk, `metadata.workloads` container counts, and the build
 * floor from `metadata.disk_pressure`. Every value is null when the node did
 * not report it (telemetry unavailable, or an agent that does not send it).
 */
final readonly class NodeCapacityData
{
    public function __construct(
        public ?int $memoryTotalBytes,
        public ?int $memoryAvailableBytes,
        /** Containers the node runs now. */
        public ?int $activeWorkloads,
        /** The most containers the node runs at once (`SAKALA_MAX_ACTIVE_CONTAINERS`). */
        public ?int $maximumActiveWorkloads,
        /** Logical CPUs the agent can use. */
        public ?int $cpuTotal,
        /** The host's one-minute load average, from `/proc/loadavg`. */
        public ?float $cpuLoad1m,
        /** Size of the filesystem that holds the agent workspace. */
        public ?int $diskTotalBytes,
        /** Free space on that filesystem. */
        public ?int $diskAvailableBytes,
        /** Below this much free space the agent refuses checkouts and builds (`SAKALA_MIN_WORKSPACE_FREE_MB`). */
        public ?int $diskMinimumFreeBytes,
        /** When the heartbeat that carried these values arrived. */
        public ?CarbonImmutable $reportedAt,
    ) {}

    /**
     * Containers the node could still start, never below zero. Null unless the
     * node reported both its running count and its maximum.
     */
    public function freeWorkloadSlots(): ?int
    {
        if ($this->activeWorkloads === null || $this->maximumActiveWorkloads === null) {
            return null;
        }

        return max(0, $this->maximumActiveWorkloads - $this->activeWorkloads);
    }
}
