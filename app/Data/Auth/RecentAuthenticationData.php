<?php

declare(strict_types=1);

namespace App\Data\Auth;

use Carbon\CarbonImmutable;

/** Until when this session counts as recently confirmed. */
final readonly class RecentAuthenticationData
{
    public function __construct(
        public CarbonImmutable $expiresAt,
    ) {}
}
