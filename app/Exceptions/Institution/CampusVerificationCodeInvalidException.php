<?php

declare(strict_types=1);

namespace App\Exceptions\Institution;

/** One answer for a wrong code, an expired one, one with no attempts left, and no pending claim. */
final class CampusVerificationCodeInvalidException extends InstitutionVerificationRuleException
{
    public const CODE = 'CAMPUS_VERIFICATION_CODE_INVALID';

    public const STATUS = 422;

    public const DESCRIPTION = 'The code is wrong, expired (30 minutes), out of attempts (5 per code), or there is no pending claim. One answer for all of them; a new code is asked with `POST auth/institution-verification`.';

    public function __construct()
    {
        parent::__construct('Kode salah atau sudah tidak berlaku. Periksa lagi, atau minta kode baru.');
    }
}
