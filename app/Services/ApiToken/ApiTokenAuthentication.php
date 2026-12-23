<?php

declare(strict_types=1);

namespace App\Services\ApiToken;

use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Models\WorkspaceMember;

/**
 * Sanctum's last word on a bearer token (Sanctum::authenticateAccessTokensUsing,
 * registered in AppServiceProvider). Fails closed: a token passes only when
 * Sanctum found it valid and every one of these holds:
 *
 * - `SAKALA_API_TOKENS_ENABLED` is on, so turning it off refuses every token
 *   at once, including those issued while it was on;
 * - it is this app's model and belongs to a User;
 * - it is bound to a workspace (a legacy row without one never passes);
 * - it has an expiry that has not passed (Sanctum alone accepts a token
 *   without one);
 * - its user is still a member of that workspace and, where it requires
 *   two-factor authentication, has it on, read fresh: turning it on makes the
 *   same token work again.
 */
final class ApiTokenAuthentication
{
    public function __invoke(mixed $token, bool $isValid): bool
    {
        if (! $isValid || ! ApiTokenPolicy::enabled()) {
            return false;
        }

        if (! $token instanceof PersonalAccessToken
            || $token->tokenable_type !== (new User)->getMorphClass()
            || $token->workspace_id === null
            || $token->isExpired()) {
            return false;
        }

        return WorkspaceMember::query()
            ->where('workspace_id', $token->workspace_id)
            ->where('user_id', $token->tokenable_id)
            ->usable()
            ->exists();
    }
}
