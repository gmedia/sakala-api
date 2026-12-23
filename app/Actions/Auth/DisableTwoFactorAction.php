<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Actions\ApiToken\RevokeAllApiTokensAction;
use App\Enums\TwoFactorNotice;
use App\Exceptions\TwoFactor\TwoFactorDisableRefusedException;
use App\Exceptions\TwoFactor\TwoFactorNotEnabledException;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Notifications\Account\TwoFactorNotification;
use App\Services\Auth\RecoveryCodes;
use App\Services\Auth\SessionGeneration;
use App\Services\Auth\TwoFactorPolicy;
use App\Support\ApiToken\ApiTokenAudit;
use App\Support\TwoFactor\TwoFactorAudit;
use Illuminate\Support\Facades\DB;

/**
 * Removes the second factor with its recovery codes, every session of the
 * account, the current one included, and every personal access token.
 */
final class DisableTwoFactorAction
{
    public function __construct(
        private readonly RecoveryCodes $recoveryCodes,
        private readonly RevokeAllApiTokensAction $revokeTokens,
    ) {}

    /**
     * @throws TwoFactorNotEnabledException
     * @throws TwoFactorDisableRefusedException
     */
    public function handle(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $locked = SessionGeneration::lockAccount($user);

            // The locked row, so a promotion to admin that just committed counts.
            // So does a team that started to require it, unless another owner did
            // so and has not committed yet: then turning it off came first.
            $requirements = TwoFactorPolicy::requirementsOf($locked);

            if ($requirements !== [] && $locked->hasTwoFactorEnabled()) {
                throw new TwoFactorDisableRefusedException($requirements, $locked->ownedTeamsRequiringTwoFactor()->orderBy('workspaces.name')->get());
            }

            if (UserTwoFactor::query()->whereNotNull('confirmed_at')->whereKey($user->id)->delete() === 0) {
                throw new TwoFactorNotEnabledException;
            }

            $this->recoveryCodes->forget($locked);
            SessionGeneration::advance($locked);
            $this->revokeTokens->handle($locked, ApiTokenAudit::REASON_TWO_FACTOR_DISABLED, $locked);
            TwoFactorAudit::record($locked, TwoFactorAudit::DISABLED);
            $locked->notify(new TwoFactorNotification(TwoFactorNotice::Disabled));
        });
    }
}
