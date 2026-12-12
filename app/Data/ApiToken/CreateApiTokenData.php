<?php

declare(strict_types=1);

namespace App\Data\ApiToken;

use App\Enums\ApiTokenScope;

/** A personal access token to create (api #130). */
final readonly class CreateApiTokenData
{
    /**
     * @param  list<ApiTokenScope>  $scopes
     */
    public function __construct(
        public string $name,
        public string $workspaceId,
        public array $scopes,
        public int $expiresInDays,
    ) {}
}
