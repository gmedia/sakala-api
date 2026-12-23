<?php

declare(strict_types=1);

namespace App\Actions\ApiToken;

use App\Data\ApiToken\ApiTokenListData;
use App\Enums\WorkspaceRole;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Models\WorkspaceMember;
use App\Services\ApiToken\ApiTokenPolicy;
use App\Services\Auth\TwoFactorPolicy;

/**
 * The user's tokens, newest first, expired ones included until
 * `sanctum:prune-expired` removes them 30 days after expiry, with the
 * workspace and the user's current role there (null when no longer a
 * member) so the list can show which scopes no longer apply. Bounded without
 * paging: at most `SAKALA_API_TOKENS_MAX_PER_USER` are unexpired, and
 * expired ones are kept 30 days.
 */
final class GetApiTokenCollectionAction
{
    public function __construct(
        private readonly ApiTokenPolicy $policy,
    ) {}

    public function handle(User $user): ApiTokenListData
    {
        $tokens = PersonalAccessToken::query()
            ->ownedBy($user)
            ->with('workspace:id,name,slug,type')
            ->latest('created_at')
            ->orderByDesc('id')
            ->get();

        $workspaceIds = $tokens->pluck('workspace_id')->filter()->unique()->values()->all();

        /** @var array<string, WorkspaceRole> $roles */
        $roles = $workspaceIds === [] ? [] : WorkspaceMember::query()
            ->where('user_id', $user->id)
            ->whereIn('workspace_id', $workspaceIds)
            ->get(['workspace_id', 'role'])
            ->mapWithKeys(static fn (WorkspaceMember $member): array => [$member->workspace_id => $member->role])
            ->all();

        /** @var list<string> $awaitingTwoFactor */
        $awaitingTwoFactor = $workspaceIds === [] || ! TwoFactorPolicy::enabled() ? [] : WorkspaceMember::query()
            ->where('user_id', $user->id)
            ->whereIn('workspace_id', $workspaceIds)
            ->awaitingTwoFactor()
            ->pluck('workspace_id')
            ->all();

        return new ApiTokenListData(
            tokens: $tokens,
            roles: $roles,
            workspacesAwaitingTwoFactor: $awaitingTwoFactor,
            limit: $this->policy->maxPerUser(),
            unexpiredCount: $tokens->filter(static fn (PersonalAccessToken $token): bool => ! $token->isExpired())->count(),
        );
    }
}
