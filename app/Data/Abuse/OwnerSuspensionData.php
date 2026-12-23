<?php

declare(strict_types=1);

namespace App\Data\Abuse;

use App\Enums\OwnerSuspensionOutcome;
use App\Models\Project;

/** What "suspend all projects of this owner" did to one project. */
final readonly class OwnerSuspensionData
{
    public function __construct(
        public Project $project,
        public OwnerSuspensionOutcome $outcome,
    ) {}
}
