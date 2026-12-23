<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\TwoFactorNotice;
use App\Models\User;
use App\Notifications\Account\TwoFactorNotification;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Bounds how many codes can be guessed against one account, from however many
 * sessions and addresses. An attempt is counted before its code is checked, so
 * requests sent at the same moment cannot share the last one; a right code
 * gives its attempt back.
 */
final class TwoFactorAttempts
{
    public function __construct(
        private readonly TwoFactorPolicy $policy,
    ) {}

    /** @throws ThrottleRequestsException */
    public function claim(User $user): void
    {
        $key = $this->budgetKey($user);

        if (RateLimiter::hit($key, TwoFactorPolicy::ATTEMPT_WINDOW_SECONDS) > $this->policy->failuresPerHour()) {
            throw new ThrottleRequestsException('Too Many Attempts.', null, [
                'Retry-After' => (string) RateLimiter::availableIn($key),
            ]);
        }
    }

    public function release(User $user): void
    {
        RateLimiter::decrement($this->budgetKey($user), TwoFactorPolicy::ATTEMPT_WINDOW_SECONDS);
    }

    /** Empties the hourly budget once the factor it protected is gone. */
    public function forget(User $user): void
    {
        RateLimiter::clear($this->budgetKey($user));
    }

    /**
     * A wrong code after a right first step. Ten within an hour mean someone
     * else may hold the first factor, so the owner is told, once per hour.
     */
    public function recordFailedLogin(User $user): void
    {
        $failures = RateLimiter::hit('two-factor-failed-login:'.$user->id, TwoFactorPolicy::ATTEMPT_WINDOW_SECONDS);

        if ($failures >= TwoFactorPolicy::FAILED_CHALLENGES_BEFORE_ALERT
            && Cache::add('two-factor-failure-alert:'.$user->id, true, TwoFactorPolicy::ATTEMPT_WINDOW_SECONDS)) {
            $user->notify(new TwoFactorNotification(TwoFactorNotice::ChallengeFailures));
        }
    }

    private function budgetKey(User $user): string
    {
        return 'two-factor-attempts:'.$user->id;
    }
}
