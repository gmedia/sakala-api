<?php

declare(strict_types=1);

namespace App\Actions\ApiToken;

use App\Enums\WorkspaceRole;
use App\Exceptions\ApiToken\ApiTokenLimitExceededException;
use App\Exceptions\TwoFactor\WorkspaceTwoFactorRequiredException;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\ApiToken\ApiTokenPolicy;
use App\Services\Auth\SessionGeneration;
use App\Support\Database\RowLock;
use Illuminate\Auth\AuthenticationException;

/**
 * The locks and checks creating and regenerating a token share, inside the
 * caller's transaction and in this order: the user row FOR NO KEY UPDATE,
 * then the workspace row FOR KEY SHARE, then (regenerating) the token row.
 *
 * - The user row serializes every token write of one account, so two
 *   requests at the same moment cannot both take the last place under the
 *   per-user limit. Deleting the account (FOR UPDATE) waits for it, and it
 *   never blocks the FOR KEY SHARE of an insert that references the user
 *   (a database or an invitation created at the same moment), which FOR
 *   UPDATE would, and could deadlock with. A password change or reset, and
 *   any change of the second factor, writes the same row and revokes the
 *   tokens it finds, so a request that waited for one must not go on:
 *   SessionGeneration::lockAccount() refuses it.
 * - The workspace row waits for a member removal, which holds it FOR UPDATE
 *   while it deletes the member's tokens; the membership read afterwards
 *   sees the removal, so no token is left behind for a member who is gone.
 *   It is the lock the token's foreign key takes anyway, so it never waits
 *   for a deployment (FOR NO KEY UPDATE).
 */
final class ApiTokenLocks
{
    /**
     * @param  User  $user  the instance the guard signed the request in with, not a re-read one
     *
     * @throws AuthenticationException when its sessions ended since the request was authenticated
     */
    public static function lockOwner(User $user): void
    {
        SessionGeneration::lockAccount($user);
    }

    /** The user's current role in the workspace, or null when it is gone or they are not a member. */
    public static function lockedRoleIn(User $user, string $workspaceId): ?WorkspaceRole
    {
        $workspace = Workspace::query()->whereKey($workspaceId)->lock(RowLock::KEY_SHARE)->first(['id']);

        if ($workspace === null) {
            return null;
        }

        return WorkspaceMember::query()
            ->where('workspace_id', $workspaceId)
            ->where('user_id', $user->id)
            ->first(['id', 'role'])
            ?->role;
    }

    /**
     * Refuses a member who may not use the workspace for want of two-factor
     * authentication. Call it after lockedRoleIn(), so a requirement being
     * turned on at the same moment is either seen or waits for the token,
     * which then stops working (ApiTokenAuthentication). lockOwner() holds
     * the factor still.
     *
     * @throws WorkspaceTwoFactorRequiredException
     */
    public static function ensureTwoFactorIn(User $user, string $workspaceId): void
    {
        Workspace::query()->findOrFail($workspaceId)->ensureTwoFactorOf($user);
    }

    /**
     * Refuses when the user already holds as many unexpired tokens as allowed,
     * not counting `$except` (a token being regenerated).
     *
     * @throws ApiTokenLimitExceededException
     */
    public static function ensureRoomFor(User $user, ApiTokenPolicy $policy, ?int $except = null): void
    {
        $limit = $policy->maxPerUser();
        $current = PersonalAccessToken::query()
            ->ownedBy($user)
            ->unexpired()
            ->when($except !== null, static fn ($query) => $query->whereKeyNot($except))
            ->count();

        if ($current >= $limit) {
            throw new ApiTokenLimitExceededException($limit, $current);
        }
    }
}
