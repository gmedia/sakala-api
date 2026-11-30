<?php

declare(strict_types=1);

namespace App\Exceptions\Institution;

/** Only an account with a verified account email may ask for campus codes. */
final class CampusVerificationAccountUnverifiedException extends InstitutionVerificationRuleException
{
    public const CODE = 'CAMPUS_VERIFICATION_ACCOUNT_UNVERIFIED';

    public const STATUS = 403;

    public const DESCRIPTION = 'The account email is not verified yet (`email_verified_at` is null). Required before asking for a campus code, so throwaway accounts cannot use up the shared code limits. Nothing was sent.';

    public function __construct()
    {
        parent::__construct('Verifikasi email akunmu dulu, lalu minta kode verifikasi kampus.');
    }
}
