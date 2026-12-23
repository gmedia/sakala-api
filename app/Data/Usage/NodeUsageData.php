<?php

declare(strict_types=1);

namespace App\Data\Usage;

/** One node's side of one day: what was metered on it, and what it reported itself. */
final class NodeUsageData
{
    public int $containerMinutes = 0;

    public int $jobSeconds = 0;

    public int $buildSeconds = 0;

    /** Build time by the node's own event times. */
    public int $observedBuildSeconds = 0;

    /** Whether a build's events are gone (they are pruned with the logs), so the time above is not the whole. */
    public bool $hasUnobservedBuild = false;

    public int $coveredSeconds = 0;

    public int $activeWorkloadSeconds = 0;

    /** Minutes with a metrics sample that reached the hourly rows. */
    public int $sampledMinutes = 0;

    /** Whether a live deployment should have run containers here. */
    public bool $hasLiveDeployment = false;
}
