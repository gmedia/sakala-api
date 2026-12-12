<?php

declare(strict_types=1);

namespace App\Actions\ApiToken;

use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Support\ApiToken\ApiTokenAudit;

/**
 * Deletes one person's tokens for workspaces they no longer belong to, each
 * with an `api_token.revoked` event (`reason` `membership_ended`). Access
 * already ended with the membership, because authentication and policies
 * read it fresh; this removes what can no longer be used. Runs in the
 * caller's transaction, which already removed the membership.
 */
final class RevokeMembershipApiTokensAction
{
    /**
     * @param  list<string>  $workspaceIds
     * @param  User|null  $actor  who ended the membership; null when the platform did
     * @return int how many tokens were deleted
     */
    public function handle(?User $actor, int $userId, array $workspaceIds): int
    {
        if ($workspaceIds === []) {
            return 0;
        }

        $tokens = PersonalAccessToken::query()
            ->where('tokenable_type', (new User)->getMorphClass())
            ->where('tokenable_id', $userId)
            ->whereIn('workspace_id', $workspaceIds)
            ->orderBy('id')
            ->get();

        foreach ($tokens as $token) {
            $token->delete();

            ApiTokenAudit::record($actor, ApiTokenAudit::REVOKED, $token, ApiTokenAudit::REASON_MEMBERSHIP_ENDED);
        }

        return $tokens->count();
    }
}
