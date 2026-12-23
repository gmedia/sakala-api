<?php

declare(strict_types=1);

namespace App\Exceptions\TwoFactor;

/** An admin account without a second factor has no admin powers while SAKALA_TWO_FACTOR_ENABLED is on (EnsureAdminHasTwoFactor). */
final class TwoFactorRequiredForAdminException extends TwoFactorRuleException
{
    public const CODE = 'TWO_FACTOR_REQUIRED_FOR_ADMIN';

    public const STATUS = 403;

    public const DESCRIPTION = 'Admin accounts must turn on two-factor authentication before using admin routes.';

    public function __construct()
    {
        parent::__construct('Akun admin wajib memakai verifikasi dua langkah. Aktifkan dulu di pengaturan akun, lalu buka lagi halaman ini.');
    }
}
