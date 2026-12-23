<?php

declare(strict_types=1);

namespace App\Enums;

/** How the first step of a login was passed. */
enum LoginMethod: string
{
    case Password = 'password';
    case Github = 'github';
    case Google = 'google';

    /** A provider login proves the account again for DeleteAccountRequest. */
    public function isOAuth(): bool
    {
        return $this !== self::Password;
    }
}
