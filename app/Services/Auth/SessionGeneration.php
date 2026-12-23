<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use App\Support\Database\RowLock;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;

/**
 * Ends every session of an account at once, whatever the session driver and
 * also for accounts without a password, which the password hash check of
 * AuthenticateConsoleSession cannot end. Each session carries the number its
 * user had at login; raising the user's number ends all the others on their
 * next request.
 *
 * A login that read the user before the raise and stores its session after it
 * carries the old number, so it ends too. Deleting session rows would miss it.
 */
final class SessionGeneration
{
    public const string SESSION_KEY = 'auth.session_generation';

    /** Stores the number `$user` was loaded with, never a re-read one. */
    public static function stamp(Session $session, User $user): void
    {
        $session->put(self::SESSION_KEY, $user->session_generation);
    }

    /** A session from before this check existed counts as generation 0. */
    public static function isCurrent(Session $session, User $user): bool
    {
        return $session->get(self::SESSION_KEY, 0) === $user->session_generation;
    }

    /**
     * Locks the account and refuses when its sessions ended since the request
     * was authenticated. The middleware checked before this lock was waited
     * for: a password reset, or a change of the second factor, that committed
     * in between must stop the request that is already running too.
     *
     * @param  User  $authenticated  the instance the guard signed the request in with, not a re-read one
     *
     * @throws AuthenticationException
     */
    public static function lockAccount(User $authenticated): User
    {
        $locked = User::query()->lock(RowLock::NO_KEY_UPDATE)->findOrFail($authenticated->id);

        self::ensureUnchanged($authenticated, $locked);

        return $locked;
    }

    /**
     * The check of lockAccount() for a caller that already holds the lock.
     *
     * @throws AuthenticationException
     */
    public static function ensureUnchanged(User $authenticated, User $locked): void
    {
        if ($locked->session_generation !== $authenticated->session_generation
            || $locked->getAuthPassword() !== $authenticated->getAuthPassword()) {
            throw new AuthenticationException(guards: ['web']);
        }
    }

    /** Call it in a transaction, on the row that transaction locked. */
    public static function advance(User $lockedUser): void
    {
        $lockedUser->increment('session_generation');
    }
}
