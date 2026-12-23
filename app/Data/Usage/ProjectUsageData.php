<?php

declare(strict_types=1);

namespace App\Data\Usage;

/** One project's use of one day while it is being added up, before it has an owner. */
final class ProjectUsageData
{
    public int $webContainerMinutes = 0;

    public int $workerContainerMinutes = 0;

    public int $jobSeconds = 0;

    public int $buildSeconds = 0;

    public int $memoryMbMinutes = 0;

    public float $cpuCoreMinutes = 0.0;

    /** Hours with a metric row whose active minutes are unknown. */
    public int $unknownHours = 0;

    /** @var array<string, true> Nodes that ran, or should have run, its containers; '' for one that no longer exists. */
    public array $nodes = [];

    public function isUnused(): bool
    {
        return $this->webContainerMinutes + $this->workerContainerMinutes + $this->jobSeconds + $this->buildSeconds === 0;
    }
}
