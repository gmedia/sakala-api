<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Auth;

use App\Data\Auth\TwoFactorProofData;

final class ConfirmIdentityRequest extends TwoFactorProofRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            // For an account without two-factor authentication.
            'password' => ['required_without_all:code,recovery_code', 'prohibits:code,recovery_code', 'string'],
            // For an account with it: the 6 digits the authenticator app shows.
            'code' => ['prohibits:recovery_code', ...self::codeRules()],
            // Or one of its recovery codes, which is spent.
            'recovery_code' => self::recoveryCodeRules(),
        ];
    }

    public function toProof(): ?TwoFactorProofData
    {
        return $this->proof();
    }

    public function password(): ?string
    {
        return $this->filled('password') ? $this->string('password')->toString() : null;
    }
}
