<?php

declare(strict_types=1);

namespace App\Enums;

/** What an account with a second factor can answer a challenge with. */
enum TwoFactorMethod: string
{
    case Totp = 'totp';
    case RecoveryCode = 'recovery_code';
}
