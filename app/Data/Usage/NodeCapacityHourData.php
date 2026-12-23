<?php

declare(strict_types=1);

namespace App\Data\Usage;

use Carbon\CarbonImmutable;

/** What one heartbeat adds to one hour of its node. */
final class NodeCapacityHourData
{
    public int $heartbeatCount = 0;

    public int $coveredSeconds = 0;

    public int $activeWorkloadSeconds = 0;

    public ?CarbonImmutable $sampledMinute = null;

    public ?int $databaseBytes = null;

    public ?int $bucketBytes = null;

    public function __construct(public readonly CarbonImmutable $hour) {}
}
