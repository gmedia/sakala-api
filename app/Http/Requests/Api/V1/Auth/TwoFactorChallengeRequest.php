<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Auth;

use App\Data\Auth\TwoFactorProofData;
use LogicException;

final class TwoFactorChallengeRequest extends TwoFactorProofRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            // The 6 digits the authenticator app shows. Send this or `recovery_code`.
            'code' => ['required_without:recovery_code', 'prohibits:recovery_code', ...self::codeRules()],
            // One of the recovery codes, for example `7K2QM-X9D4T`.
            'recovery_code' => ['required_without:code', ...self::recoveryCodeRules()],
        ];
    }

    public function toProof(): TwoFactorProofData
    {
        return $this->proof() ?? throw new LogicException('Validation lets no request without a code through.');
    }
}
