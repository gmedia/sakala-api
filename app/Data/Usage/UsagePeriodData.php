<?php

declare(strict_types=1);

namespace App\Data\Usage;

use App\Support\Usage\UsageDay;

/** WIB days from `$from` through `$to`, both included. */
final readonly class UsagePeriodData
{
    public function __construct(
        public UsageDay $from,
        public UsageDay $to,
    ) {}

    /** @return list<UsageDay> Oldest first. */
    public function days(): array
    {
        $days = [];

        for ($day = $this->from; $day->date <= $this->to->date; $day = $day->addDays(1)) {
            $days[] = $day;
        }

        return $days;
    }
}
