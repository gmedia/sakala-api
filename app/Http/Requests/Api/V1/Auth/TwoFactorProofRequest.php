<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Auth;

use App\Data\Auth\TwoFactorProofData;
use App\Enums\TwoFactorMethod;
use App\Services\Auth\RecoveryCodes;
use App\Services\Auth\Totp;
use Illuminate\Foundation\Http\FormRequest;

/** An authenticator code (`code`) or a recovery code (`recovery_code`), one of them. */
abstract class TwoFactorProofRequest extends FormRequest
{
    /** @return list<string> */
    protected static function codeRules(): array
    {
        return ['string', 'digits:'.Totp::DIGITS];
    }

    /** @return list<string> */
    protected static function recoveryCodeRules(): array
    {
        return ['string', 'regex:'.RecoveryCodes::PATTERN];
    }

    /** What people copy along with a code: spaces, and a recovery code's hyphen and letter case. */
    protected function prepareForValidation(): void
    {
        if (is_string($code = $this->input('code'))) {
            $this->merge(['code' => preg_replace('/\s+/', '', $code)]);
        }

        if (is_string($recoveryCode = $this->input('recovery_code'))) {
            $this->merge(['recovery_code' => RecoveryCodes::normalize($recoveryCode)]);
        }
    }

    protected function proof(): ?TwoFactorProofData
    {
        return match (true) {
            $this->filled('code') => new TwoFactorProofData(TwoFactorMethod::Totp, $this->string('code')->toString()),
            $this->filled('recovery_code') => new TwoFactorProofData(TwoFactorMethod::RecoveryCode, $this->string('recovery_code')->toString()),
            default => null,
        };
    }
}
