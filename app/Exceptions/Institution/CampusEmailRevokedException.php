<?php

declare(strict_types=1);

namespace App\Exceptions\Institution;

/** An admin revoked this account's claim of the address and has not allowed it again. */
final class CampusEmailRevokedException extends InstitutionVerificationRuleException
{
    public const CODE = 'CAMPUS_EMAIL_REVOKED';

    public const STATUS = 422;

    public const DESCRIPTION = 'An admin revoked this account\'s verification of this address (canonical form). The account cannot claim it again until an admin allows it. Other accounts and other addresses are not affected. Nothing was sent.';

    public function __construct()
    {
        parent::__construct('Verifikasi email kampus ini dicabut admin Sakala, jadi alamat ini belum bisa dipakai lagi di akunmu. Hubungi admin Sakala kalau menurutmu ini keliru.');
    }
}
