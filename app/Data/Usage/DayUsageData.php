<?php

declare(strict_types=1);

namespace App\Data\Usage;

/** Everything one day used, by project and by node, as read from the sources. */
final class DayUsageData
{
    /** @var array<string, ProjectUsageData> */
    private array $projects = [];

    /** @var array<string, NodeUsageData> */
    private array $nodes = [];

    public function project(string $id): ProjectUsageData
    {
        return $this->projects[$id] ??= new ProjectUsageData;
    }

    public function node(string $id): NodeUsageData
    {
        return $this->nodes[$id] ??= new NodeUsageData;
    }

    /** @return array<string, ProjectUsageData> */
    public function projects(): array
    {
        return $this->projects;
    }

    /** @return array<string, NodeUsageData> Nodes that still exist. */
    public function nodes(): array
    {
        return array_diff_key($this->nodes, ['' => true]);
    }
}
