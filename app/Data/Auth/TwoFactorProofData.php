<?php

declare(strict_types=1);

namespace App\Data\Auth;

use App\Enums\TwoFactorMethod;
use SensitiveParameter;

/** A code someone typed, and which kind it claims to be. */
final readonly class TwoFactorProofData
{
    public function __construct(
        public TwoFactorMethod $method,
        #[SensitiveParameter]
        public string $code,
    ) {}
}
