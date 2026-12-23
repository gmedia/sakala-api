<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Data\Auth\TwoFactorProofData;
use App\Enums\TwoFactorMethod;
use App\Enums\TwoFactorNotice;
use App\Exceptions\TwoFactor\TwoFactorCodeInvalidException;
use App\Exceptions\TwoFactor\TwoFactorNotEnabledException;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Notifications\Account\TwoFactorNotification;
use App\Support\Database\RowLock;
use App\Support\TwoFactor\TwoFactorAudit;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\DB;

/**
 * Checks a second factor and spends it. Each code works once: the update that
 * spends it only matches a code nobody spent yet, so of two requests with the
 * same code the database lets one through.
 */
final class TwoFactorVerifier
{
    public function __construct(
        private readonly Totp $totp,
        private readonly RecoveryCodes $recoveryCodes,
        private readonly TwoFactorAttempts $attempts,
    ) {}

    /**
     * @return User the account as it was, under lock, when the code was spent
     *
     * @throws TwoFactorCodeInvalidException
     * @throws TwoFactorNotEnabledException
     * @throws ThrottleRequestsException
     */
    public function spend(User $user, TwoFactorProofData $proof): User
    {
        $this->attempts->claim($user);

        // Slow, so before the transaction. Whether it is still unused is
        // decided inside.
        $recoveryCode = $proof->method === TwoFactorMethod::RecoveryCode
            ? $this->recoveryCodes->match($user, $proof->code)
            : null;

        $verified = DB::transaction(function () use ($user, $proof, $recoveryCode): ?User {
            $locked = User::query()->lock(RowLock::NO_KEY_UPDATE)->findOrFail($user->id);
            $twoFactor = UserTwoFactor::query()->whereNotNull('confirmed_at')->find($user->id);

            if ($twoFactor === null) {
                throw new TwoFactorNotEnabledException;
            }

            $spent = match ($proof->method) {
                TwoFactorMethod::Totp => $this->spendTotp($twoFactor, $proof->code),
                TwoFactorMethod::RecoveryCode => $recoveryCode !== null && $this->recoveryCodes->spend($recoveryCode),
            };

            if ($spent && $proof->method === TwoFactorMethod::RecoveryCode) {
                $remaining = $this->recoveryCodes->remaining($locked);
                TwoFactorAudit::record($locked, TwoFactorAudit::RECOVERY_CODE_USED, ['remaining' => $remaining]);
                $locked->notify(new TwoFactorNotification(TwoFactorNotice::RecoveryCodeUsed, $remaining));
            }

            return $spent ? $locked : null;
        });

        if ($verified === null) {
            throw new TwoFactorCodeInvalidException;
        }

        $this->attempts->release($user);

        return $verified;
    }

    private function spendTotp(UserTwoFactor $twoFactor, string $code): bool
    {
        $step = $this->totp->matchingStep($twoFactor->secret, $code, $twoFactor->last_used_step);

        return $step !== null && UserTwoFactor::query()
            ->whereKey($twoFactor->user_id)
            ->where(static fn ($query) => $query->whereNull('last_used_step')->orWhere('last_used_step', '<', $step))
            ->update(['last_used_step' => $step]) === 1;
    }
}
