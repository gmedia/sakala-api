<?php

declare(strict_types=1);

namespace App\Exceptions\TwoFactor;

/** The account has no confirmed second factor. */
final class TwoFactorNotEnabledException extends TwoFactorRuleException
{
    public const CODE = 'TWO_FACTOR_NOT_ENABLED';

    public const STATUS = 409;

    public const DESCRIPTION = 'Two-factor authentication is not on for this account.';

    public function __construct()
    {
        parent::__construct('Verifikasi dua langkah belum aktif di akun ini.');
    }
}
