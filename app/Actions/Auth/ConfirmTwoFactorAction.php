<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Enums\TwoFactorNotice;
use App\Exceptions\TwoFactor\TwoFactorAlreadyEnabledException;
use App\Exceptions\TwoFactor\TwoFactorCodeInvalidException;
use App\Exceptions\TwoFactor\TwoFactorEnrolmentExpiredException;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Notifications\Account\TwoFactorNotification;
use App\Services\Auth\RecoveryCodes;
use App\Services\Auth\SessionGeneration;
use App\Services\Auth\Totp;
use App\Support\TwoFactor\TwoFactorAudit;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * Turns two-factor authentication on with the first code of a pending secret.
 * That code is spent, so it cannot also pass the next login. Every session
 * ends, because each was opened without a second factor; the caller keeps its
 * own by stamping it again. Personal access tokens stay.
 */
final class ConfirmTwoFactorAction
{
    public function __construct(
        private readonly Totp $totp,
        private readonly RecoveryCodes $recoveryCodes,
    ) {}

    /**
     * @return list<string> the recovery codes, readable this once
     *
     * @throws TwoFactorAlreadyEnabledException
     * @throws TwoFactorEnrolmentExpiredException
     * @throws TwoFactorCodeInvalidException
     */
    public function handle(User $user, #[SensitiveParameter] string $code): array
    {
        $pending = $this->pendingEnrolment($user);
        $secret = $pending->secret;
        $step = $this->totp->matchingStep($secret, $code) ?? throw new TwoFactorCodeInvalidException;

        // Slow, so only for a right code and before the transaction.
        $codes = $this->recoveryCodes->generate();
        $hashes = $this->recoveryCodes->hash($codes);

        $locked = DB::transaction(function () use ($user, $secret, $step, $hashes): User {
            $locked = SessionGeneration::lockAccount($user);
            $twoFactor = $this->pendingEnrolment($locked);

            // Enrolment started again meanwhile: the code belongs to the old secret.
            if (! hash_equals($twoFactor->secret, $secret)) {
                throw new TwoFactorEnrolmentExpiredException;
            }

            $twoFactor->forceFill([
                'confirmed_at' => now(),
                'pending_expires_at' => null,
                'last_used_step' => $step,
                'recovery_codes_generated_at' => now(),
            ])->save();

            $this->recoveryCodes->replace($locked, $hashes);
            $locked->forceFill(['credentials_added_at' => now()])->save();
            SessionGeneration::advance($locked);
            TwoFactorAudit::record($locked, TwoFactorAudit::ENABLED);
            $locked->notify(new TwoFactorNotification(TwoFactorNotice::Enabled));

            return $locked;
        });

        // The caller's session goes on as the account was under the lock. Not
        // refresh(): that could pick up a password reset from after it, and
        // carry the session past the reset.
        $user->setRawAttributes($locked->getAttributes(), sync: true);

        return $codes;
    }

    private function pendingEnrolment(User $user): UserTwoFactor
    {
        $twoFactor = UserTwoFactor::query()->find($user->id);

        if ($twoFactor?->isConfirmed() === true) {
            throw new TwoFactorAlreadyEnabledException;
        }

        if ($twoFactor === null || ! $twoFactor->isPendingEnrolment()) {
            throw new TwoFactorEnrolmentExpiredException;
        }

        return $twoFactor;
    }
}
