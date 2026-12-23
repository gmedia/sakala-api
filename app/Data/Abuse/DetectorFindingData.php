<?php

declare(strict_types=1);

namespace App\Data\Abuse;

use App\Enums\AbuseDetectorRule;
use App\Enums\AbuseReportSeverity;
use Carbon\CarbonImmutable;

/** What a detector found about one project, before it becomes a report. */
final readonly class DetectorFindingData
{
    /**
     * @param  CarbonImmutable  $startedAt  Start of the oldest minute the finding rests on.
     * @param  CarbonImmutable  $endedAt  End of the newest one.
     * @param  CarbonImmutable  $restsOnFrom  Start of the newest minutes that would be enough by themselves. A finding rests on something new only when all of these are.
     * @param  array<string, int>  $thresholds
     * @param  list<array<string, mixed>>  $minutes  Oldest first, each with a unique `ended_at` per container it is about.
     * @param  array<string, mixed>  $context  Shown as measured last.
     */
    public function __construct(
        public AbuseDetectorRule $rule,
        public AbuseReportSeverity $severity,
        public CarbonImmutable $startedAt,
        public CarbonImmutable $endedAt,
        public CarbonImmutable $restsOnFrom,
        public array $thresholds,
        public array $minutes,
        public array $context = [],
    ) {}
}
