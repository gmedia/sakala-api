<?php

declare(strict_types=1);

namespace App\Exceptions\Institution;

/** The feature is on but the campus limit profile is not installed. */
final class CampusVerificationUnavailableException extends InstitutionVerificationRuleException
{
    public const CODE = 'CAMPUS_VERIFICATION_UNAVAILABLE';

    public const STATUS = 503;

    public const DESCRIPTION = 'The "Kampus terverifikasi" limit profile is not installed (`php artisan institutions:install-campus-profile`), so a verification would grant nothing. Nothing was sent.';

    public function __construct()
    {
        parent::__construct('Verifikasi kampus sedang tidak tersedia. Coba lagi nanti atau hubungi admin Sakala.');
    }
}
