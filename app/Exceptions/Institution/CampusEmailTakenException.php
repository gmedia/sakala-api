<?php

declare(strict_types=1);

namespace App\Exceptions\Institution;

/** Another account confirmed the same address first. */
final class CampusEmailTakenException extends InstitutionVerificationRuleException
{
    public const CODE = 'CAMPUS_EMAIL_TAKEN';

    public const STATUS = 409;

    public const DESCRIPTION = 'Another account confirmed the same address (without `+tag`) first, and it is still verified or in grace there. Only answered on confirm, to someone who received a code for the address.';

    public function __construct()
    {
        parent::__construct('Email kampus ini sudah dipakai untuk verifikasi akun lain. Kalau itu bukan kamu, hubungi admin Sakala.');
    }
}
