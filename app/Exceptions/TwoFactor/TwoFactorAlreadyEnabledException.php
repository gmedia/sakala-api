<?php

declare(strict_types=1);

namespace App\Exceptions\TwoFactor;

/** Replacing the secret means disabling first, so the old one is never dropped silently. */
final class TwoFactorAlreadyEnabledException extends TwoFactorRuleException
{
    public const CODE = 'TWO_FACTOR_ALREADY_ENABLED';

    public const STATUS = 409;

    public const DESCRIPTION = 'Two-factor authentication is already on for this account. Disable it first to set up another authenticator.';

    public function __construct()
    {
        parent::__construct('Verifikasi dua langkah sudah aktif di akun ini. Matikan dulu kalau mau menggantinya.');
    }
}
