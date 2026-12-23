<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Auth;

final class ConfirmTwoFactorRequest extends TwoFactorProofRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            // The first 6 digits the authenticator app shows for the new secret.
            'code' => ['required', ...self::codeRules()],
        ];
    }

    public function code(): string
    {
        return $this->string('code')->toString();
    }
}
