<?php

declare(strict_types=1);

namespace App\Enums;

/** How a session can prove again that its owner is present. */
enum ReauthenticationMethod: string
{
    case Password = 'password';
    case Totp = 'totp';
    case RecoveryCode = 'recovery_code';
    /** The account has neither a password nor a second factor: sign in at the provider again. */
    case Login = 'login';
}
