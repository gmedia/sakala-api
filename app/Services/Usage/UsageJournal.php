<?php

declare(strict_types=1);

namespace App\Services\Usage;

use App\Data\Usage\UsagePeriodData;
use App\Enums\UsageDayState;
use App\Enums\UsageDayStatus;
use App\Models\MeteredDay;
use App\Support\Usage\UsageDay;
use Carbon\CarbonImmutable;

/** What metering can say about each day of a period, for readers of its results. */
final class UsageJournal
{
    public function __construct(private readonly UsageCalendar $calendar) {}

    /** @return array<string, array{state: UsageDayState, entry: MeteredDay|null}> By day, oldest first. */
    public function read(UsagePeriodData $period): array
    {
        $entries = MeteredDay::query()->whereBetween('day', [$period->from->date, $period->to->date])->get()->keyBy('day');
        $first = $this->calendar->firstDay();
        $today = UsageDay::containing(CarbonImmutable::now())->date;
        $days = [];

        foreach ($period->days() as $day) {
            $entry = $entries->get($day->date);
            $days[$day->date] = [
                'state' => $entry === null
                    ? $this->stateWithoutEntry($day, $first, $today)
                    : $this->stateOf($entry),
                'entry' => $entry,
            ];
        }

        return $days;
    }

    private function stateOf(MeteredDay $entry): UsageDayState
    {
        return match ($entry->status) {
            UsageDayStatus::Closed => UsageDayState::Closed,
            UsageDayStatus::Missed => UsageDayState::Missed,
            // `usage:meter --day` may have counted a day that was still running: half a day is no figure yet.
            UsageDayStatus::Metered => $this->calendar->isCounted($entry) ? UsageDayState::Metered : UsageDayState::Pending,
        };
    }

    private function stateWithoutEntry(UsageDay $day, ?UsageDay $first, string $today): UsageDayState
    {
        $began = $day->date >= $today || ($first !== null && $day->date >= $first->date);

        return $began ? UsageDayState::Pending : UsageDayState::Unavailable;
    }
}
