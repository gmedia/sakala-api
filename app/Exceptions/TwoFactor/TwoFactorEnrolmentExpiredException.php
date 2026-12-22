<?php

declare(strict_types=1);

namespace App\Exceptions\TwoFactor;

/** There is no pending secret to confirm: none was made, it expired, or a newer one replaced it. */
final class TwoFactorEnrolmentExpiredException extends TwoFactorRuleException
{
    public const CODE = 'TWO_FACTOR_ENROLMENT_EXPIRED';

    public const STATUS = 409;

    public const DESCRIPTION = 'There is no pending secret to confirm: none was made, 15 minutes passed, or a newer one replaced it. Start enrolment again.';

    public function __construct()
    {
        parent::__construct('Kode QR ini sudah tidak berlaku. Mulai lagi pengaturan verifikasi dua langkahnya.');
    }
}
