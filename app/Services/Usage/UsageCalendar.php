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
    public function __construct(private readonly UsagePolicy $policy) {}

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

        return $days->first(fn (MeteredDay $day): bool => $this->isCounted($day))?->day;
    }

    /** The day that must be dealt with by now: yesterday, or in the first hours of the WIB day the one before. */
    public function expectedDay(CarbonImmutable $now): string
    {
        return UsageDay::containing($now->subHours(UsagePolicy::EXPECTED_BY_HOUR))->addDays(-1)->date;
    }

    /**
     * Whether a day up to the expected one has collected data that was not
     * metered. A day without any, such as one while metering was off, waits
     * for nothing.
     */
    public function isBehind(CarbonImmutable $now): bool
    {
        $first = $this->firstDay();

        if ($first === null) {
            return false;
        }

        $expected = $this->expectedDay($now);
        $oldestKept = $this->policy->oldestKeptDay($now);
        $journal = MeteredDay::query()->get()->keyBy('day');

        for ($day = $first->date < $oldestKept->date ? $oldestKept : $first; $day->date <= $expected; $day = $day->addDays(1)) {
            if (! $this->isCounted($journal->get($day->date)) && $this->wasCollected($day)) {
                return true;
            }
        }

        return false;
    }

    /** Whether a node reported on this day while metering was on. */
    public function wasCollected(UsageDay $day): bool
    {
        return AgentNodeCapacityHour::query()->where('hour', '>=', $day->start)->where('hour', '<', $day->end)->exists();
    }

    /** Whether the whole day was dealt with: `usage:meter --day` may have counted one that was still running. */
    public function isCounted(?MeteredDay $day): bool
    {
        return $day !== null
            && ($day->status->isFinal() || $day->computed_at->greaterThanOrEqualTo(UsageDay::fromDate($day->day)->end));
    }
}
