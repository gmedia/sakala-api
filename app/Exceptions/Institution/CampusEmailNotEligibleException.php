<?php

declare(strict_types=1);

namespace App\Exceptions\Institution;

/** The address is not under a suffix this installation accepts. */
final class CampusEmailNotEligibleException extends InstitutionVerificationRuleException
{
    public const CODE = 'CAMPUS_EMAIL_NOT_ELIGIBLE';

    public const STATUS = 422;

    public const DESCRIPTION = 'The address is not a campus email this installation accepts: its domain is not under an allowed suffix (`ac.id` on Sakala), it is the suffix itself, or it is not a valid address. Nothing was sent.';

    public function __construct()
    {
        parent::__construct('Pakai email kampus dengan akhiran .ac.id, misalnya nama@mhs.kampusmu.ac.id.');
    }
}
