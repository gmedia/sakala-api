<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Data\Auth\PendingTwoFactorLoginData;
use App\Enums\LoginMethod;
use App\Http\Requests\Api\V1\Auth\DeleteAccountRequest;
use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;

/**
 * The only way into a Console session, whatever proved the first step: an
 * account with a second factor gets a pending login instead of a session.
 * A new login method must go through here (the last test of TwoFactorLoginTest).
 */
final class ConsoleLogin
{
    public function __construct(
        private readonly PendingTwoFactorLogin $pending,
        private readonly RecentAuthentication $recentAuthentication,
    ) {}

    /** Null when the user is signed in; otherwise the login waits for its second factor. */
    public function start(User $user, LoginMethod $method): ?PendingTwoFactorLoginData
    {
        if ($user->hasTwoFactorEnabled()) {
            return $this->challenge($user, $method);
        }

        $this->signIn($user, $method);

        return null;
    }

    /** Whoever was signed in on this session is signed out: a pending login never sits on top of a full one. */
    public function challenge(User $user, LoginMethod $method): PendingTwoFactorLoginData
    {
        $guard = $this->guard();

        if ($guard->check()) {
            $guard->logoutCurrentDevice();
        }

        return $this->pending->begin($guard->getSession(), $user, $method);
    }

    /** Signs in under a new session ID. Call it only once every factor the account has was proven. */
    public function signIn(User $user, LoginMethod $method): void
    {
        $guard = $this->guard();

        $guard->login($user);
        $guard->getSession()->regenerate();

        $this->recordSignIn($user, $method);
    }

    /** What a session that just signed in carries, and the account's last login time. */
    public function recordSignIn(User $user, LoginMethod $method): void
    {
        $session = $this->guard()->getSession();

        $this->pending->forget($session);
        SessionGeneration::stamp($session, $user);
        $this->recentAuthentication->mark($session);

        if ($method->isOAuth()) {
            $session->put(DeleteAccountRequest::OAUTH_AUTHENTICATED_AT, now()->getTimestamp());
        }

        $user->forceFill(['last_login_at' => now()])->save();
    }

    private function guard(): SessionGuard
    {
        /** @var SessionGuard */
        return Auth::guard('web');
    }
}
