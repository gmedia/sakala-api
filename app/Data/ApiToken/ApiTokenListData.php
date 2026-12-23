<?php

declare(strict_types=1);

namespace App\Data\ApiToken;

use App\Enums\WorkspaceRole;
use App\Models\PersonalAccessToken;
use Illuminate\Database\Eloquent\Collection;

/** The user's tokens and their current role in each token's workspace. */
final readonly class ApiTokenListData
{
    /**
     * @param  Collection<int, PersonalAccessToken>  $tokens
     * @param  array<string, WorkspaceRole>  $roles  workspace ID => role; absent when no longer a member
     * @param  list<string>  $workspacesAwaitingTwoFactor  IDs of workspaces closed to the user until they turn on two-factor authentication
     */
    public function __construct(
        public Collection $tokens,
        public array $roles,
        public array $workspacesAwaitingTwoFactor,
        public int $limit,
        public int $unexpiredCount,
    ) {}
}
