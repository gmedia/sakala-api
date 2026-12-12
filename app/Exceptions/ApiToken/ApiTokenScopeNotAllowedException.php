<?php

declare(strict_types=1);

namespace App\Exceptions\ApiToken;

use App\Enums\ApiTokenScope;
use App\Enums\WorkspaceRole;

/** A requested scope is above the account's current role in the token's workspace. */
final class ApiTokenScopeNotAllowedException extends ApiTokenRuleException
{
    public const CODE = 'API_TOKEN_SCOPE_NOT_ALLOWED';

    public const STATUS = 422;

    public const CONTEXT = ['scopes' => 'string-list', 'role' => 'string'];

    public const DESCRIPTION = 'A requested scope needs a higher role in the workspace than the account has now: `scopes` lists the refused ones, `role` is the current role (`owner`, `member`, or `viewer`).';

    /**
     * @param  list<ApiTokenScope>  $scopes
     */
    public function __construct(
        public readonly array $scopes,
        public readonly WorkspaceRole $role,
    ) {
        parent::__construct(sprintf('Peranmu di workspace ini %s, jadi izin ini tidak tersedia: %s.', $role->label(), implode(', ', array_map(static fn (ApiTokenScope $scope): string => $scope->value, $scopes))));
    }

    /** @return array{scopes: list<string>, role: string} */
    public function context(): array
    {
        return [
            'scopes' => array_map(static fn (ApiTokenScope $scope): string => $scope->value, $this->scopes),
            'role' => $this->role->value,
        ];
    }
}
