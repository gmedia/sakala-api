<?php

declare(strict_types=1);

namespace App\Exceptions\TwoFactor;

use App\Enums\OAuthProvider;
use App\Enums\ReauthenticationMethod;

/** The session has to prove again that its owner is present (RecentAuthentication). */
final class RecentAuthenticationRequiredException extends TwoFactorRuleException
{
    public const CODE = 'REAUTHENTICATION_REQUIRED';

    public const STATUS = 403;

    public const CONTEXT = ['methods' => 'string-list', 'providers' => 'string-list'];

    public const DESCRIPTION = 'The last login or confirmation on this session is too old. `methods` lists what this account can confirm with: `password`, `totp`, or `recovery_code` through `POST /api/v1/auth/confirm`, or `login`, which means signing in again at one of `providers` (`github`, `google`), the ones this account is linked to; empty for every other method.';

    /**
     * @param  list<ReauthenticationMethod>  $methods
     * @param  list<OAuthProvider>  $providers  the linked providers, when `$methods` offers Login
     */
    public function __construct(
        public readonly array $methods,
        public readonly array $providers = [],
    ) {
        parent::__construct(in_array(ReauthenticationMethod::Login, $methods, true)
            ? 'Demi keamanan, masuk ulang lewat GitHub atau Google dulu, lalu ulangi langkah ini.'
            : 'Demi keamanan, konfirmasi dulu bahwa ini kamu, lalu ulangi langkah ini.');
    }

    /** @return array{methods: list<string>, providers: list<string>} */
    public function context(): array
    {
        return [
            'methods' => array_map(static fn (ReauthenticationMethod $method): string => $method->value, $this->methods),
            'providers' => array_map(static fn (OAuthProvider $provider): string => $provider->value, $this->providers),
        ];
    }
}
