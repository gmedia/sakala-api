<?php

declare(strict_types=1);

namespace App\Data\ApiToken;

use App\Models\PersonalAccessToken;
use SensitiveParameter;

/**
 * A token that was just created or regenerated, with its plaintext. The only
 * place the plaintext exists: it is shown once and never stored.
 */
final readonly class NewApiTokenData
{
    public function __construct(
        public PersonalAccessToken $token,
        #[SensitiveParameter]
        public string $plainTextToken,
    ) {}
}
