<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Enums\TwoFactorNotice;
use App\Exceptions\TwoFactor\TwoFactorNotEnabledException;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Notifications\Account\TwoFactorNotification;
use App\Services\Auth\RecoveryCodes;
use App\Services\Auth\SessionGeneration;
use App\Support\TwoFactor\TwoFactorAudit;
use Illuminate\Support\Facades\DB;

/** Replaces the whole set; every earlier code stops working, used or not. */
final class RegenerateRecoveryCodesAction
{
    public function __construct(
        private readonly RecoveryCodes $recoveryCodes,
    ) {}

    /**
     * @return list<string> the new codes, readable this once
     *
     * @throws TwoFactorNotEnabledException
     */
    public function handle(User $user): array
    {
        if (! $user->hasTwoFactorEnabled()) {
            throw new TwoFactorNotEnabledException;
        }

        $codes = $this->recoveryCodes->generate();
        $hashes = $this->recoveryCodes->hash($codes);

        DB::transaction(function () use ($user, $hashes): void {
            $locked = SessionGeneration::lockAccount($user);
            $twoFactor = UserTwoFactor::query()->whereNotNull('confirmed_at')->find($user->id)
                ?? throw new TwoFactorNotEnabledException;

            $twoFactor->update(['recovery_codes_generated_at' => now()]);
            $this->recoveryCodes->replace($locked, $hashes);
            $locked->forceFill(['credentials_added_at' => now()])->save();
            TwoFactorAudit::record($locked, TwoFactorAudit::RECOVERY_CODES_REGENERATED);
            $locked->notify(new TwoFactorNotification(TwoFactorNotice::RecoveryCodesRegenerated));
        });

        return $codes;
    }
}
