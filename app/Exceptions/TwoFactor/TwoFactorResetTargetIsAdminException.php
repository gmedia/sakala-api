<?php

declare(strict_types=1);

namespace App\Exceptions\TwoFactor;

/**
 * Between a reset and the next enrolment a password alone opens an account,
 * and whoever opens it can enrol. For an admin account that person would be an
 * admin, so its role goes first and comes back once the owner enrolled.
 */
final class TwoFactorResetTargetIsAdminException extends TwoFactorRuleException
{
    public const CODE = 'TWO_FACTOR_RESET_TARGET_IS_ADMIN';

    public const STATUS = 409;

    public const DESCRIPTION = 'The account is an admin. Take the admin role away first, and give it back after its owner enrolled again.';

    public function __construct()
    {
        parent::__construct('Akun ini admin. Cabut dulu peran adminnya, lalu reset. Kembalikan perannya setelah pemiliknya mengaktifkan lagi verifikasi dua langkah.');
    }
}
