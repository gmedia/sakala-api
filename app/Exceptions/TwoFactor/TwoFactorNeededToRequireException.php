<?php

declare(strict_types=1);

namespace App\Exceptions\TwoFactor;

/** An owner without a second factor tried to require one of the team: it would lock the owner out too. */
final class TwoFactorNeededToRequireException extends TwoFactorRuleException
{
    public const CODE = 'TWO_FACTOR_NEEDED_TO_REQUIRE';

    public const STATUS = 422;

    public const DESCRIPTION = 'The owner must turn on two-factor authentication on their own account before requiring it of the team.';

    public function __construct()
    {
        parent::__construct('Aktifkan dulu verifikasi dua langkah di akunmu sebelum mewajibkannya untuk tim.');
    }
}
