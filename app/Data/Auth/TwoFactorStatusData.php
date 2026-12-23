<?php

declare(strict_types=1);

namespace App\Data\Auth;

use Carbon\CarbonImmutable;

final readonly class TwoFactorStatusData
{
    public function __construct(
        public bool $available,
        public bool $required,
        public ?CarbonImmutable $confirmedAt,
        public ?CarbonImmutable $recoveryCodesGeneratedAt,
        public int $recoveryCodesRemaining,
    ) {}
}
