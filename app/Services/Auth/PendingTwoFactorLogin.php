<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Data\Auth\PendingTwoFactorLoginData;
use App\Enums\LoginMethod;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use RuntimeException;

/**
 * The one thing a session holds between the first step of a login and the
 * second factor. Nobody is signed in meanwhile, so every `auth:web` route
 * stays closed without a check of its own.
 */
final class PendingTwoFactorLogin
{
    public const string SESSION_KEY = 'auth.two_factor.pending';

    /**
     * Starts from an empty session under a new ID, so nothing planted before
     * the login survives it.
     */
    public function begin(Session $session, User $user, LoginMethod $method): PendingTwoFactorLoginData
    {
        $session->invalidate();
        $session->regenerateToken();

        $pending = new PendingTwoFactorLoginData(
            userId: $user->id,
            loginMethod: $method,
            credentialFingerprint: $this->fingerprint($user),
            expiresAt: now()->getTimestamp() + TwoFactorPolicy::CHALLENGE_SECONDS,
        );

        $session->put(self::SESSION_KEY, [
            'user_id' => $pending->userId,
            'login_method' => $method->value,
            'credential_fingerprint' => $pending->credentialFingerprint,
            'expires_at' => $pending->expiresAt,
        ]);

        return $pending;
    }

    /** Null when there is none, or it expired. */
    public function find(Session $session): ?PendingTwoFactorLoginData
    {
        $stored = $session->get(self::SESSION_KEY);

        if (! is_array($stored)) {
            return null;
        }

        $pending = new PendingTwoFactorLoginData(
            userId: $stored['user_id'],
            loginMethod: LoginMethod::from($stored['login_method']),
            credentialFingerprint: $stored['credential_fingerprint'],
            expiresAt: $stored['expires_at'],
        );

        return $pending->expiresInSeconds() > 0 ? $pending : null;
    }

    public function forget(Session $session): void
    {
        $session->forget(self::SESSION_KEY);
    }

    /**
     * False once the password changed, or every session of the account was
     * ended, after the first step: the login has to start again.
     */
    public function stillValidFor(PendingTwoFactorLoginData $pending, User $user): bool
    {
        return $pending->userId === $user->id
            && hash_equals($pending->credentialFingerprint, $this->fingerprint($user));
    }

    private function fingerprint(User $user): string
    {
        $key = (string) config('app.key');

        if ($key === '') {
            throw new RuntimeException('APP_KEY is not set.');
        }

        return hash_hmac('sha256', $user->session_generation.'|'.$user->getAuthPassword(), $key);
    }
}
