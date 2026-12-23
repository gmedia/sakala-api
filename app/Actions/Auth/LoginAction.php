<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Data\Auth\LoginData;
use App\Data\Auth\PendingTwoFactorLoginData;
use App\Enums\LoginMethod;
use App\Exceptions\Auth\EmailNotVerifiedException;
use App\Models\User;
use App\Services\Auth\ConsoleLogin;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;

final class LoginAction
{
    public function __construct(
        private readonly ConsoleLogin $consoleLogin,
    ) {}

    /** The signed-in user, or the login that still waits for its second factor. */
    public function handle(LoginData $data): User|PendingTwoFactorLoginData
    {
        /** @var SessionGuard $guard */
        $guard = Auth::guard('web');

        // The guard only runs this callback after the password matched, so
        // the distinct error is limited to callers who already know it and
        // cannot be used to probe which emails are registered.
        $emailUnverified = false;
        // Refused by the guard as well, so nobody is signed in on the password
        // alone; the challenge starts below instead.
        $challengedUser = null;

        $authenticated = $guard->attemptWhen(
            [
                'email' => $data->email,
                'password' => $data->password,
            ],
            static function (User $user) use (&$emailUnverified, &$challengedUser): bool {
                $emailUnverified = $user->email_verified_at === null;

                if (! $emailUnverified && $user->hasTwoFactorEnabled()) {
                    $challengedUser = $user;
                }

                return ! $emailUnverified && $challengedUser === null;
            },
        );

        if ($emailUnverified) {
            throw new EmailNotVerifiedException;
        }

        if ($challengedUser instanceof User) {
            return $this->consoleLogin->challenge($challengedUser, LoginMethod::Password);
        }

        if (! $authenticated) {
            throw new AuthenticationException(guards: ['web']);
        }

        $user = $guard->user();

        if (! $user instanceof User) {
            throw new AuthenticationException(guards: ['web']);
        }

        $this->consoleLogin->recordSignIn($user, LoginMethod::Password);

        return $user->fresh() ?? $user;
    }
}
