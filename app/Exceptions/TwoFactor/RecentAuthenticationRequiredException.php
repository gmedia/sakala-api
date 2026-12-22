<?php

declare(strict_types=1);

namespace App\Exceptions\TwoFactor;

use App\Enums\ReauthenticationMethod;

/** The session has to prove again that its owner is present (RecentAuthentication). */
final class RecentAuthenticationRequiredException extends TwoFactorRuleException
{
    public const CODE = 'REAUTHENTICATION_REQUIRED';

    public const STATUS = 403;

    public const CONTEXT = ['methods' => 'string-list'];

    public const DESCRIPTION = 'The last login or confirmation on this session is too old. `methods` lists what this account can confirm with: `password`, `totp`, or `recovery_code` through `POST /api/v1/auth/confirm`, or `login`, which means signing in at the provider again.';

    /** @param  list<ReauthenticationMethod>  $methods */
    public function __construct(
        public readonly array $methods,
    ) {
        parent::__construct(in_array(ReauthenticationMethod::Login, $methods, true)
            ? 'Demi keamanan, masuk ulang lewat GitHub atau Google dulu, lalu ulangi langkah ini.'
            : 'Demi keamanan, konfirmasi dulu bahwa ini kamu, lalu ulangi langkah ini.');
    }

    /** @return array{methods: list<string>} */
    public function context(): array
    {
        return ['methods' => array_map(static fn (ReauthenticationMethod $method): string => $method->value, $this->methods)];
    }
}
