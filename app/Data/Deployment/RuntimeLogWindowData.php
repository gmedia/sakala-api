<?php

declare(strict_types=1);

namespace App\Data\Deployment;

use Carbon\CarbonImmutable;

/** The effective time window of a runtime log search: `recorded_at >= since` and `< until`. */
final readonly class RuntimeLogWindowData
{
    public function __construct(
        public CarbonImmutable $since,
        public CarbonImmutable $until,
    ) {}
}
