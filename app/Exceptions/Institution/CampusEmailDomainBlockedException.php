<?php

declare(strict_types=1);

namespace App\Exceptions\Institution;

/** An admin, or the configuration, refuses addresses under this domain. */
final class CampusEmailDomainBlockedException extends InstitutionVerificationRuleException
{
    public const CODE = 'CAMPUS_EMAIL_DOMAIN_BLOCKED';

    public const STATUS = 422;

    public const DESCRIPTION = 'Addresses under this domain are not accepted for campus verification (an admin block or `SAKALA_CAMPUS_EMAIL_BLOCKED_DOMAINS`). Existing claims are not affected. Nothing was sent.';

    public function __construct()
    {
        parent::__construct('Email dari domain ini belum bisa dipakai untuk verifikasi kampus. Kalau menurutmu ini keliru, hubungi admin Sakala.');
    }
}
