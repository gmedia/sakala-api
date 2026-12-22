<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Actions\ApiToken\RevokeAllApiTokensAction;
use App\Enums\TwoFactorNotice;
use App\Exceptions\TwoFactor\TwoFactorNotEnabledException;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Notifications\Account\TwoFactorNotification;
use App\Services\Auth\RecoveryCodes;
use App\Services\Auth\SessionGeneration;
use App\Support\ApiToken\ApiTokenAudit;
use App\Support\Database\RowLock;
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

    /** @throws TwoFactorNotEnabledException */
    public function handle(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $locked = User::query()->lock(RowLock::NO_KEY_UPDATE)->findOrFail($user->id);

            if (UserTwoFactor::query()->whereNotNull('confirmed_at')->whereKey($user->id)->delete() === 0) {
                throw new TwoFactorNotEnabledException;
            }

            $this->recoveryCodes->forget($locked);
            SessionGeneration::advance($locked);
            $this->revokeTokens->handle($locked, ApiTokenAudit::REASON_TWO_FACTOR_DISABLED);
            TwoFactorAudit::record($locked, TwoFactorAudit::DISABLED);
            $locked->notify(new TwoFactorNotification(TwoFactorNotice::Disabled));
        });
    }
}
