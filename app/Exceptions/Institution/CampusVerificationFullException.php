<?php

declare(strict_types=1);

namespace App\Exceptions\Institution;

/** The installation holds as many active claims as it allows. */
final class CampusVerificationFullException extends InstitutionVerificationRuleException
{
    public const CODE = 'CAMPUS_VERIFICATION_FULL';

    public const STATUS = 422;

    public const DESCRIPTION = 'Verified and grace claims across the installation reached `SAKALA_CAMPUS_VERIFICATION_MAX_ACTIVE`. Answered before any email is sent, and again on confirm if the last place was taken meanwhile. Renewing or changing the address of an active claim never counts again.';

    public function __construct()
    {
        parent::__construct('Kuota verifikasi kampus sedang penuh. Coba lagi nanti.');
    }
}
