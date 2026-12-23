<?php

declare(strict_types=1);

namespace App\Enums;

/** What TwoFactorNotification tells the account owner. */
enum TwoFactorNotice: string
{
    case Enabled = 'enabled';
    case Disabled = 'disabled';
    /** By an admin, or an operator on the server, for an owner who lost the device. */
    case ResetByAdmin = 'reset_by_admin';
    case RecoveryCodesRegenerated = 'recovery_codes_regenerated';
    case RecoveryCodeUsed = 'recovery_code_used';
    case ChallengeFailures = 'challenge_failures';
}
