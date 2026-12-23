<?php

declare(strict_types=1);

namespace App\Actions\ApiToken;

use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Support\ApiToken\ApiTokenAudit;
use Illuminate\Support\Facades\DB;

/**
 * Revokes every token of an account, in every workspace: "Cabut semua" in
 * the Console, and what a password change or reset, turning off or resetting
 * two-factor authentication, and deleting the account do. One
 * `api_token.revoked_all` event with the count, only when there was at least
 * one token. Runs in the caller's transaction when there is one.
 */
final class RevokeAllApiTokensAction
{
    /**
     * @param  string  $reason  one of the ApiTokenAudit::REASON_* that say they are for REVOKED_ALL, or REASON_USER
     * @param  User|null  $actor  who did it: the owner, an admin, or null for an operator on the server
     * @return int how many tokens were revoked
     */
    public function handle(User $user, string $reason, ?User $actor): int
    {
        return DB::transaction(function () use ($user, $reason, $actor): int {
            $count = PersonalAccessToken::query()->ownedBy($user)->delete();

            if ($count > 0) {
                ApiTokenAudit::recordRevokedAll($actor, $user, $count, $reason);
            }

            return $count;
        });
    }
}
