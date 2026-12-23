<?php

declare(strict_types=1);

namespace App\Data\Usage;

use App\Enums\UsageProjectState;

/** What one project adds to a workspace's usage over the period. */
final readonly class UsageReportProjectData
{
    public function __construct(
        public string $projectId,
        public UsageProjectState $state,
        /** Null unless the project is still the workspace's. */
        public ?string $name,
        public ?string $slug,
        public ComputeUsageData $compute,
    ) {}
}
