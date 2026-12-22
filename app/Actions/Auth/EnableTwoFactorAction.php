<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Data\Auth\TwoFactorEnrolmentData;
use App\Exceptions\TwoFactor\TwoFactorAlreadyEnabledException;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Services\Auth\Totp;
use App\Services\Auth\TwoFactorPolicy;
use App\Support\Database\RowLock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Starts enrolment with a new secret, replacing one that was never confirmed.
 * Nothing about signing in changes until ConfirmTwoFactorAction.
 */
final class EnableTwoFactorAction
{
    public function __construct(
        private readonly Totp $totp,
    ) {}

    /** @throws TwoFactorAlreadyEnabledException */
    public function handle(User $user): TwoFactorEnrolmentData
    {
        $secret = $this->totp->generateSecret();
        $expiresAt = CarbonImmutable::now()->addMinutes(TwoFactorPolicy::ENROLMENT_MINUTES);

        DB::transaction(function () use ($user, $secret, $expiresAt): void {
            User::query()->lock(RowLock::NO_KEY_UPDATE)->findOrFail($user->id);

            $twoFactor = UserTwoFactor::query()->findOrNew($user->id);

            if ($twoFactor->exists && $twoFactor->isConfirmed()) {
                throw new TwoFactorAlreadyEnabledException;
            }

            $twoFactor->fill([
                'user_id' => $user->id,
                'secret' => $secret,
                'pending_expires_at' => $expiresAt,
            ])->save();
        });

        return new TwoFactorEnrolmentData($secret, $this->totp->uri($secret, $user->email), $expiresAt);
    }
}
