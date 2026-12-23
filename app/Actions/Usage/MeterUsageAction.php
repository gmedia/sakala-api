<?php

declare(strict_types=1);

namespace App\Actions\Usage;

use App\Enums\UsageDayStatus;
use App\Models\MeteredDay;
use App\Services\Usage\UsageCalendar;
use App\Services\Usage\UsagePolicy;
use App\Support\Usage\UsageDay;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Meters every finished day that still needs it, oldest first: days missed
 * while the scheduler was down, and once per WIB day the open ones again for
 * late data. Each day commits on its own, and one that fails does not hold
 * the others up; the next run tries it again.
 */
final class MeterUsageAction
{
    public function __construct(
        private readonly MeterUsageDayAction $meterDay,
        private readonly UsageCalendar $calendar,
        private readonly UsagePolicy $policy,
    ) {}

    /** @return array{metered: int, failed: int} */
    public function handle(): array
    {
        $now = CarbonImmutable::now()->utc();
        $first = $this->calendar->firstDay();
        $result = ['metered' => 0, 'failed' => 0];

        if ($first === null) {
            return $result;
        }

        $oldestKept = $this->policy->oldestKeptDay($now);
        $today = UsageDay::containing($now);
        $done = MeteredDay::query()
            ->where(static fn ($query) => $query
                ->where('status', '!=', UsageDayStatus::Metered)
                ->orWhere('computed_at', '>=', $today->start))
            ->pluck('day')
            ->flip();

        for ($day = $first->date < $oldestKept->date ? $oldestKept : $first; $day->date < $today->date; $day = $day->addDays(1)) {
            if ($done->has($day->date)) {
                continue;
            }

            try {
                $this->meterDay->handle($day);
                $result['metered']++;
            } catch (Throwable $exception) {
                report($exception);
                $result['failed']++;
            }
        }

        return $result;
    }
}
