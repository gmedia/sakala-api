<?php

declare(strict_types=1);

namespace App\Support\Usage;

use App\Data\Admin\TimeRangeData;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * One WIB calendar day as a UTC range. WIB is UTC+7 without daylight saving,
 * so every day is 24 hours and starts on a whole UTC hour: hourly rows never
 * straddle two days.
 */
final readonly class UsageDay
{
    public const HOURS = 24;

    public const MINUTES = 1440;

    public const SECONDS = 86400;

    private const DATE_FORMAT = 'Y-m-d';

    private function __construct(
        /** `YYYY-MM-DD`, as stored in every `day` column. */
        public string $date,
        /** First second of the day, UTC. */
        public CarbonImmutable $start,
        /** First second of the next day, UTC. */
        public CarbonImmutable $end,
    ) {}

    public static function containing(CarbonInterface $moment): self
    {
        $start = CarbonImmutable::instance($moment)->setTimezone(TimeRangeData::TIMEZONE)->startOfDay();

        return new self($start->format(self::DATE_FORMAT), $start->utc(), $start->addDay()->utc());
    }

    public static function fromDate(string $date): self
    {
        $start = CarbonImmutable::createFromFormat('!'.self::DATE_FORMAT, $date, TimeRangeData::TIMEZONE);

        if (! $start instanceof CarbonImmutable || $start->format(self::DATE_FORMAT) !== $date) {
            throw new InvalidArgumentException("Not a date in YYYY-MM-DD: {$date}");
        }

        return self::containing($start);
    }

    public function addDays(int $days): self
    {
        return self::containing($this->start->addDays($days));
    }

    /** Whole seconds of `[$from, $to)` that fall in this day. */
    public function secondsWithin(CarbonInterface $from, CarbonInterface $to): int
    {
        return max(0, min($to->getTimestamp(), $this->end->getTimestamp()) - max($from->getTimestamp(), $this->start->getTimestamp()));
    }
}
