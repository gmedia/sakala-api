<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Enums\EmailVerificationOutcome;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\DB;

/** Marks the login email as verified. The caller has checked the signature of the link. */
final class VerifyEmailAction
{
    public function handle(int $userId, string $hash): EmailVerificationOutcome
    {
        $verified = null;

        $outcome = DB::transaction(function () use ($userId, $hash, &$verified): EmailVerificationOutcome {
            $user = User::query()->lockForUpdate()->find($userId);

            if (! $user instanceof User || ! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
                return EmailVerificationOutcome::Invalid;
            }

            if ($user->hasVerifiedEmail()) {
                return EmailVerificationOutcome::AlreadyVerified;
            }

            $user->markEmailAsVerified();
            $verified = $user;

            return EmailVerificationOutcome::Verified;
        });

        if ($verified instanceof User) {
            event(new Verified($verified));
        }

        return $outcome;
    }
}
