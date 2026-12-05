<?php

declare(strict_types=1);

namespace App\Data\Notification;

use App\Enums\UptimeFailureReason;
use Carbon\CarbonImmutable;

/** What the uptime emails (`app_unreachable`, `app_recovered`) say: fixed text, never the app's response. */
final readonly class UptimeAlertMailData
{
    public function __construct(
        /** The first failed check of the incident. */
        public CarbonImmutable $since,
        /** Failed checks in a row when the app counted as down. */
        public int $failures,
        public UptimeFailureReason $reason,
        public ?int $statusCode = null,
        /** The check that made it up again; only on `app_recovered`. */
        public ?CarbonImmutable $recoveredAt = null,
    ) {}
}
