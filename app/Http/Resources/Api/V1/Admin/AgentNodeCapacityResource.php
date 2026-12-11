<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Admin;

use App\Data\Agent\NodeCapacityData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a node had free at its last heartbeat: CPU, memory, disk, and
 * container slots. Every value is null when the node did not report it, and
 * null never means zero or unlimited. The values are as old as `reported_at`;
 * an offline node keeps showing its last report.
 *
 * @property NodeCapacityData $resource
 */
final class AgentNodeCapacityResource extends JsonResource
{
    /** @var string|null */
    public static $wrap = null;

    /** @return array<string, int|float|string|null> */
    public function toArray(Request $request): array
    {
        $capacity = $this->resource;

        return [
            'memory_total_bytes' => $capacity->memoryTotalBytes,
            'memory_available_bytes' => $capacity->memoryAvailableBytes,
            /** Containers the node runs. */
            'active_workloads' => $capacity->activeWorkloads,
            /** The most containers the node runs at once (`SAKALA_MAX_ACTIVE_CONTAINERS`). */
            'maximum_active_workloads' => $capacity->maximumActiveWorkloads,
            /** `maximum_active_workloads` minus `active_workloads`, never below 0. */
            'free_workload_slots' => $capacity->freeWorkloadSlots(),
            /** Logical CPUs the agent can use. */
            'cpu_total' => $capacity->cpuTotal,
            /**
             * The host's one-minute load average (`/proc/loadavg`): runnable processes, so a value above `cpu_total`
             * means work is waiting for a CPU.
             */
            'cpu_load_1m' => $capacity->cpuLoad1m,
            /** Size of the filesystem that holds the agent workspace, where builds and checkouts run. */
            'disk_total_bytes' => $capacity->diskTotalBytes,
            /** Free space on that filesystem. */
            'disk_available_bytes' => $capacity->diskAvailableBytes,
            /** Below this much free space the agent refuses checkouts and builds (`SAKALA_MIN_WORKSPACE_FREE_MB`). */
            'disk_minimum_free_bytes' => $capacity->diskMinimumFreeBytes,
            /** When the heartbeat that carried these values arrived, the same as the node's `last_seen_at`. */
            'reported_at' => $capacity->reportedAt?->toAtomString(),
        ];
    }
}
