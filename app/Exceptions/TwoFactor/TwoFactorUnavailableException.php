<?php

declare(strict_types=1);

namespace App\Exceptions\TwoFactor;

/** Requiring two-factor authentication while SAKALA_TWO_FACTOR_ENABLED is off: no member could enrol. */
final class TwoFactorUnavailableException extends TwoFactorRuleException
{
    public const CODE = 'TWO_FACTOR_UNAVAILABLE';

    public const STATUS = 409;

    public const DESCRIPTION = 'This installation has two-factor authentication turned off, so a team cannot start requiring it.';

    public function __construct()
    {
        parent::__construct('Verifikasi dua langkah belum tersedia di Sakala ini, jadi belum bisa diwajibkan.');
    }
}
