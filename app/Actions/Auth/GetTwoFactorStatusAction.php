<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Data\Auth\TwoFactorStatusData;
use App\Models\User;
use App\Services\Auth\RecoveryCodes;
use App\Services\Auth\TwoFactorPolicy;

final class GetTwoFactorStatusAction
{
    public function __construct(
        private readonly RecoveryCodes $recoveryCodes,
    ) {}

    public function handle(User $user): TwoFactorStatusData
    {
        // A secret still waiting for its first code is not a second factor.
        $twoFactor = $user->twoFactor()->whereNotNull('confirmed_at')->first();

        return new TwoFactorStatusData(
            available: TwoFactorPolicy::enabled(),
            requirements: TwoFactorPolicy::requirementsOf($user),
            confirmedAt: $twoFactor?->confirmed_at,
            recoveryCodesGeneratedAt: $twoFactor?->recovery_codes_generated_at,
            recoveryCodesRemaining: $twoFactor === null ? 0 : $this->recoveryCodes->remaining($user),
        );
    }
}
