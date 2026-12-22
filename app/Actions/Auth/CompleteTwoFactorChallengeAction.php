<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Data\Auth\TwoFactorProofData;
use App\Exceptions\TwoFactor\TwoFactorChallengeExpiredException;
use App\Exceptions\TwoFactor\TwoFactorCodeInvalidException;
use App\Exceptions\TwoFactor\TwoFactorNotEnabledException;
use App\Models\User;
use App\Services\Auth\ConsoleLogin;
use App\Services\Auth\PendingTwoFactorLogin;
use App\Services\Auth\TwoFactorAttempts;
use App\Services\Auth\TwoFactorVerifier;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Exceptions\ThrottleRequestsException;

/** The second step of a login: a right code turns the pending login into a session. */
final class CompleteTwoFactorChallengeAction
{
    public function __construct(
        private readonly PendingTwoFactorLogin $pendingLogin,
        private readonly TwoFactorVerifier $verifier,
        private readonly TwoFactorAttempts $attempts,
        private readonly ConsoleLogin $login,
    ) {}

    /**
     * @throws TwoFactorChallengeExpiredException
     * @throws TwoFactorCodeInvalidException
     * @throws ThrottleRequestsException
     */
    public function handle(Session $session, TwoFactorProofData $proof): User
    {
        $pending = $this->pendingLogin->find($session) ?? $this->expire($session);
        $user = User::query()->find($pending->userId);

        if ($user === null || ! $this->pendingLogin->stillValidFor($pending, $user)) {
            $this->expire($session);
        }

        try {
            $verified = $this->verifier->spend($user, $proof);
        } catch (TwoFactorCodeInvalidException $exception) {
            $this->attempts->recordFailedLogin($user);

            throw $exception;
        } catch (TwoFactorNotEnabledException) {
            $this->expire($session);
        }

        // Read again under lock: the password may have changed since the check above.
        if (! $this->pendingLogin->stillValidFor($pending, $verified)) {
            $this->expire($session);
        }

        $this->login->signIn($verified, $pending->loginMethod);

        return $verified;
    }

    private function expire(Session $session): never
    {
        $this->pendingLogin->forget($session);

        throw new TwoFactorChallengeExpiredException;
    }
}
