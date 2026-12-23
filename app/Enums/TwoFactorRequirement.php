<?php

declare(strict_types=1);

namespace App\Enums;

/** Why an account cannot turn its second factor off (TwoFactorPolicy::requirementsOf()). */
enum TwoFactorRequirement: string
{
    /** It has the admin role. */
    case AdminRole = 'admin_role';
    /** It owns a team that requires two-factor authentication of its members. */
    case TeamOwner = 'team_owner';
}
