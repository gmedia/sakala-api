<?php

declare(strict_types=1);

namespace App\Exceptions\TwoFactor;

/** The code is wrong, outside its time window, or already spent. Which one is not said. */
final class TwoFactorCodeInvalidException extends TwoFactorRuleException
{
    public const CODE = 'TWO_FACTOR_CODE_INVALID';

    public const STATUS = 422;

    public const DESCRIPTION = 'The authenticator or recovery code is wrong, too old, or was already used once.';

    public function __construct()
    {
        parent::__construct('Kode salah, sudah kedaluwarsa, atau sudah pernah dipakai. Coba kode yang baru.');
    }
}
