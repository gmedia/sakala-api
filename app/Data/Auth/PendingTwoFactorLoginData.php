<?php

declare(strict_types=1);

namespace App\Data\Auth;

use App\Enums\LoginMethod;
use App\Enums\TwoFactorMethod;

/** A login that passed its first step and waits for the second factor. */
final readonly class PendingTwoFactorLoginData
{
    public function __construct(
        public int $userId,
        public LoginMethod $loginMethod,
        /** Ties the login to the password and session generation it started with. */
        public string $credentialFingerprint,
        /** Unix time. */
        public int $expiresAt,
    ) {}

    public function expiresInSeconds(): int
    {
        return max(0, $this->expiresAt - now()->getTimestamp());
    }

    /** @return list<TwoFactorMethod> */
    public function methods(): array
    {
        return TwoFactorMethod::cases();
    }
}
