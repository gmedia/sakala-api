<?php

declare(strict_types=1);

namespace App\Data\Auth;

use Carbon\CarbonImmutable;
use SensitiveParameter;

/** A new secret, shown to its owner once while it waits for its first code. */
final readonly class TwoFactorEnrolmentData
{
    public function __construct(
        #[SensitiveParameter]
        public string $secret,
        #[SensitiveParameter]
        public string $otpauthUri,
        public CarbonImmutable $expiresAt,
    ) {}
}
