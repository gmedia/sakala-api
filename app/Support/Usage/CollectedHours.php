<?php

declare(strict_types=1);

namespace App\Support\Usage;

use App\Models\AgentNodeCapacityHour;
use Carbon\CarbonInterface;

/**
 * The hours of a day in which metering collected node data. Time outside them
 * was before metering was turned on, while it was off, or while no node was in
 * contact, and is not counted.
 */
final readonly class CollectedHours
{
    /** @param  array<int, int>  $starts  Timestamps of the first second of each hour. */
    private function __construct(private array $starts) {}

    public static function of(UsageDay $day): self
    {
        return new self(AgentNodeCapacityHour::query()
            ->where('hour', '>=', $day->start)
            ->where('hour', '<', $day->end)
            ->distinct()
            ->get(['hour'])
            ->map(static fn (AgentNodeCapacityHour $row): int => $row->hour->getTimestamp())
            ->all());
    }

    /** Whole seconds of `[$from, $to)` that fall in these hours. */
    public function secondsWithin(CarbonInterface $from, CarbonInterface $to): int
    {
        $seconds = 0;

        foreach ($this->starts as $start) {
            $seconds += max(0, min($to->getTimestamp(), $start + CarbonInterface::SECONDS_PER_MINUTE * CarbonInterface::MINUTES_PER_HOUR) - max($from->getTimestamp(), $start));
        }

        return $seconds;
    }
}
