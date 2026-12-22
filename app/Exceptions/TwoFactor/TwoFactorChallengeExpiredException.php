<?php

declare(strict_types=1);

namespace App\Exceptions\TwoFactor;

/** No login on this session waits for a second factor, or no longer. */
final class TwoFactorChallengeExpiredException extends TwoFactorRuleException
{
    public const CODE = 'TWO_FACTOR_CHALLENGE_EXPIRED';

    public const STATUS = 409;

    public const DESCRIPTION = 'This session has no login waiting for a second factor: it never had one, 5 minutes passed, or the account changed its password or two-factor setting meanwhile. Sign in again from the start.';

    public function __construct()
    {
        parent::__construct('Waktu verifikasi sudah habis. Masuk lagi dari awal.');
    }
}
