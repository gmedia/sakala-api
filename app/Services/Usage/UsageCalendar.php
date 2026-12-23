<?php

declare(strict_types=1);

namespace App\Services\Usage;

use App\Enums\UsageDayStatus;
use App\Models\AgentNodeCapacityHour;
use App\Models\MeteredDay;
use App\Support\Usage\UsageDay;
use Carbon\CarbonImmutable;

/** Which days metering has dealt with, and which it should have. */
final class UsageCalendar
{
    /** The first day of the journal, or before there is one the day collecting began; null when it never did. */
    public function firstDay(): ?UsageDay
    {
        $first = MeteredDay::query()->min('day');

        if ($first !== null) {
            return UsageDay::fromDate((string) $first);
        }

        $hour = AgentNodeCapacityHour::query()->min('hour');

        return $hour === null ? null : UsageDay::containing(CarbonImmutable::parse($hour)->utc());
    }

    /** The latest day that was counted after it ended. */
    public function lastMeteredDay(CarbonImmutable $now): ?string
    {
        $days = MeteredDay::query()
            ->where('status', '!=', UsageDayStatus::Missed)
            ->where('day', '<', UsageDay::containing($now)->date)
            ->orderByDesc('day')
            ->lazy();

        return $days->first(fn (MeteredDay $day): bool => $this->isDone($day))?->day;
    }

    /** The day that must be dealt with by now: yesterday, or in the first hours of the WIB day the one before. */
    public function expectedDay(CarbonImmutable $now): string
    {
        return UsageDay::containing($now->subHours(UsagePolicy::EXPECTED_BY_HOUR))->addDays(-1)->date;
    }

    /** Whether the expected day was not dealt with although collecting began by then. */
    public function isBehind(CarbonImmutable $now): bool
    {
        $first = $this->firstDay();
        $expected = $this->expectedDay($now);

        return $first !== null
            && $first->date <= $expected
            && ! $this->isDone(MeteredDay::query()->find($expected));
    }

    /** `usage:meter --day` may have counted a day that was still running. */
    private function isDone(?MeteredDay $day): bool
    {
        return $day !== null
            && ($day->status->isFinal() || $day->computed_at->greaterThanOrEqualTo(UsageDay::fromDate($day->day)->end));
    }
}
