<?php

declare(strict_types=1);

namespace App\Exceptions\TwoFactor;

/** An account that must have a second factor (TwoFactorPolicy::requiredFor()) cannot turn it off. */
final class TwoFactorDisableRefusedException extends TwoFactorRuleException
{
    public const CODE = 'TWO_FACTOR_DISABLE_REFUSED';

    public const STATUS = 409;

    public const DESCRIPTION = 'Two-factor authentication is required for this account, so it cannot be turned off.';

    public function __construct()
    {
        parent::__construct('Akun admin wajib memakai verifikasi dua langkah, jadi tidak bisa dimatikan.');
    }
}
