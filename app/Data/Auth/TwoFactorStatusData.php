<?php

declare(strict_types=1);

namespace App\Data\Auth;

use App\Enums\TwoFactorRequirement;
use Carbon\CarbonImmutable;

final readonly class TwoFactorStatusData
{
    /** @param  list<TwoFactorRequirement>  $requirements  why it cannot be turned off; empty when it can */
    public function __construct(
        public bool $available,
        public array $requirements,
        public ?CarbonImmutable $confirmedAt,
        public ?CarbonImmutable $recoveryCodesGeneratedAt,
        public int $recoveryCodesRemaining,
    ) {}
}
