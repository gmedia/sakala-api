<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\OAuthProvider;
use App\Enums\ReauthenticationMethod;
use App\Exceptions\TwoFactor\RecentAuthenticationRequiredException;
use App\Models\OAuthAccount;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;

/**
 * Step-up: whether this session proved recently that its owner is present, by
 * signing in (second factor included) or through `POST auth/confirm`.
 */
final class RecentAuthentication
{
    public const string SESSION_KEY = 'auth.confirmed_at';

    public function mark(Session $session): void
    {
        $session->put(self::SESSION_KEY, now()->getTimestamp());
    }

    public function isRecent(Session $session): bool
    {
        $confirmedAt = $session->get(self::SESSION_KEY);

        return is_int($confirmedAt) && now()->getTimestamp() - $confirmedAt <= TwoFactorPolicy::reauthenticationSeconds();
    }

    /** @throws RecentAuthenticationRequiredException */
    public function ensure(Session $session, User $user): void
    {
        if (! $this->isRecent($session)) {
            throw $this->refusal($user);
        }
    }

    /**
     * The step-up of an action that asks for one only from accounts with a
     * second factor: a stolen session must not get around it.
     *
     * @throws RecentAuthenticationRequiredException
     */
    public function ensureWithTwoFactor(Request $request, User $user): void
    {
        if ($user->hasTwoFactorEnabled()) {
            $this->ensure($request->session(), $user);
        }
    }

    public function refusal(User $user): RecentAuthenticationRequiredException
    {
        $methods = $this->methodsFor($user);

        return new RecentAuthenticationRequiredException(
            $methods,
            in_array(ReauthenticationMethod::Login, $methods, true) ? $this->providersOf($user) : [],
        );
    }

    /** @return list<OAuthProvider> */
    private function providersOf(User $user): array
    {
        return array_values($user->oauthAccounts()->orderBy('provider')->get(['id', 'provider'])
            ->map(static fn (OAuthAccount $account): OAuthProvider => $account->provider)->unique()->all());
    }

    /**
     * An account with a second factor confirms with that factor: a password
     * alone must not be enough to remove it.
     *
     * @return list<ReauthenticationMethod>
     */
    public function methodsFor(User $user): array
    {
        return match (true) {
            $user->hasTwoFactorEnabled() => [ReauthenticationMethod::Totp, ReauthenticationMethod::RecoveryCode],
            $user->password !== null => [ReauthenticationMethod::Password],
            default => [ReauthenticationMethod::Login],
        };
    }
}
