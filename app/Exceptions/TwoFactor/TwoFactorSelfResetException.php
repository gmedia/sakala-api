<?php

declare(strict_types=1);

namespace App\Exceptions\TwoFactor;

/** An admin reset is for someone else's lost device, not a way around the rules of the own account. */
final class TwoFactorSelfResetException extends TwoFactorRuleException
{
    public const CODE = 'TWO_FACTOR_SELF_RESET';

    public const STATUS = 409;

    public const DESCRIPTION = 'Admins cannot reset their own two-factor authentication.';

    public function __construct()
    {
        parent::__construct('Kamu tidak bisa mereset verifikasi dua langkah akunmu sendiri. Kelola lewat pengaturan akun.');
    }
}
