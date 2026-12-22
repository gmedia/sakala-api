<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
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

    /** Call it in a transaction, on the row that transaction locked. */
    public static function advance(User $lockedUser): void
    {
        $lockedUser->increment('session_generation');
    }
}
