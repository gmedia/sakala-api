<?php

declare(strict_types=1);

namespace App\Data\Project;

use Carbon\CarbonImmutable;

/**
 * One idle window of the idle sweep: the workspaces it applies to (by limit
 * profile, plus those without a profile when the global setting resolves to
 * it) and the moment before which their projects count as idle. Class seats
 * (ADR-026) are listed apart: a profile without its own value, and a seat
 * without a profile, follow the class seat default, not the global setting.
 */
final readonly class IdleWindowData
{
    /**
     * @param  list<string>  $profileIds  Profiles of workspaces other than class seats.
     * @param  list<string>  $seatProfileIds  Profiles of class seats.
     */
    public function __construct(
        public int $minutes,
        public CarbonImmutable $cutoff,
        public array $profileIds,
        public bool $unprofiled,
        public array $seatProfileIds = [],
        public bool $unprofiledSeats = false,
    ) {}
}
