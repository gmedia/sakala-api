<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Data\Auth\RecentAuthenticationData;
use App\Data\Auth\TwoFactorProofData;
use App\Exceptions\TwoFactor\RecentAuthenticationRequiredException;
use App\Exceptions\TwoFactor\TwoFactorCodeInvalidException;
use App\Models\User;
use App\Services\Auth\RecentAuthentication;
use App\Services\Auth\TwoFactorPolicy;
use App\Services\Auth\TwoFactorVerifier;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Step-up on a session that is already signed in: a code when the account has
 * a second factor, otherwise its password.
 */
final class ConfirmIdentityAction
{
    public function __construct(
        private readonly RecentAuthentication $recentAuthentication,
        private readonly TwoFactorVerifier $verifier,
    ) {}

    /**
     * @throws RecentAuthenticationRequiredException when the account cannot confirm with what was sent
     * @throws TwoFactorCodeInvalidException
     * @throws ValidationException
     */
    public function handle(Session $session, User $user, ?TwoFactorProofData $proof, #[SensitiveParameter] ?string $password): RecentAuthenticationData
    {
        if ($user->hasTwoFactorEnabled()) {
            $this->verifier->spend($user, $proof ?? $this->refuse($user));
        } else {
            $this->checkPassword($user, $password ?? $this->refuse($user));
        }

        $this->recentAuthentication->mark($session);

        return new RecentAuthenticationData(
            CarbonImmutable::now()->addSeconds(TwoFactorPolicy::reauthenticationSeconds()),
        );
    }

    private function checkPassword(User $user, #[SensitiveParameter] string $password): void
    {
        if ($user->password === null) {
            $this->refuse($user);
        }

        if (! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages(['password' => __('validation.current_password')]);
        }
    }

    private function refuse(User $user): never
    {
        throw new RecentAuthenticationRequiredException($this->recentAuthentication->methodsFor($user));
    }
}
