<?php

declare(strict_types=1);

namespace App\Data\Usage;

/** One node's side of one day: what was metered on it, and what it reported itself. */
final class NodeUsageData
{
    public int $containerMinutes = 0;

    /** Jobs that reached into the day. */
    public int $jobRuns = 0;

    /** How long their containers ran, by the node's own measure; the middle of the possible range where it gave none. */
    public float $jobContainerSeconds = 0.0;

    /** How far the time above may be off either way, because some containers' end is not known. */
    public float $jobContainerDoubtSeconds = 0.0;

    public int $buildSeconds = 0;

    /** Build time by the node's own event times. */
    public int $observedBuildSeconds = 0;

    /** Whether a build's events are gone (they are pruned with the logs), so the time above is not the whole. */
    public bool $hasUnobservedBuild = false;

    public int $coveredSeconds = 0;

    public int $activeWorkloadSeconds = 0;

    public int $heartbeatCount = 0;

    /** Minutes with a metrics sample that reached the hourly rows. */
    public int $sampledMinutes = 0;

    /** Whether a live deployment should have run containers here. */
    public bool $hasLiveDeployment = false;
}
