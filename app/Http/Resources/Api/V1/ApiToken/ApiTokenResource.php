<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\ApiToken;

use App\Enums\ApiTokenScope;
use App\Enums\WorkspaceRole;
use App\Models\PersonalAccessToken;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A personal access token as its owner sees it in the Console (api #130).
 * Never the plaintext and never its hash; the plaintext is only in
 * NewApiTokenResource, once.
 *
 * @property PersonalAccessToken $resource
 */
final class ApiTokenResource extends JsonResource
{
    /** The owner's current role in the token's workspace; null when no longer a member. */
    private ?WorkspaceRole $role = null;

    public function withRole(?WorkspaceRole $role): static
    {
        $this->role = $role;

        return $this;
    }

    /** False for a token just made: that is refused while the workspace waits for the owner's second factor. */
    private bool $awaitingTwoFactor = false;

    public function awaitingTwoFactor(bool $awaitingTwoFactor): static
    {
        $this->awaitingTwoFactor = $awaitingTwoFactor;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $token = $this->resource;
        $scopes = $token->scopes();
        $workspace = $token->workspace;

        return [
            'id' => $token->id,
            'name' => $token->name,
            /**
             * The workspace the token opens, and the owner's current role there (null once they are no longer a
             * member; such a token is refused). Null only for a token issued without one, which is always refused.
             *
             * @var array{id: string, name: string, slug: string, role: WorkspaceRole|null}|null
             */
            'workspace' => $workspace === null ? null : [
                'id' => $workspace->id,
                'name' => $workspace->name,
                'slug' => $workspace->slug,
                'role' => $this->role,
            ],
            /** @var list<ApiTokenScope> */
            'scopes' => $scopes,
            /**
             * Scopes the owner's current role no longer allows, for example `deploy` after a demotion to viewer:
             * the token keeps them, but every request that needs them is refused. Every scope when the owner is no
             * longer a member.
             *
             * @var list<ApiTokenScope>
             */
            'inactive_scopes' => $this->role === null ? $scopes : ApiTokenScope::notAllowedFor($scopes, $this->role),
            /**
             * Whether the token is refused for now because its workspace requires two-factor authentication and the
             * account has not turned it on. The same token works again once it has.
             */
            'awaiting_two_factor' => $this->awaitingTwoFactor,
            /** When the token stops working; never null for a token issued by Sakala. */
            'expires_at' => $token->expires_at?->toAtomString(),
            /** Whether the token has expired; it is listed until 30 days after `expires_at`, then pruned. */
            'expired' => $token->isExpired(),
            /** The last request the token authenticated, at most a minute stale; null when never used (or since regenerated). */
            'last_used_at' => $token->last_used_at?->toAtomString(),
            /** The IP address of that request. */
            'last_used_ip' => $token->last_used_ip,
            /** The `User-Agent` of that request, at most 255 characters. */
            'last_used_user_agent' => $token->last_used_user_agent,
            /** When the token was created, or last regenerated. */
            'created_at' => $token->created_at?->toAtomString(),
        ];
    }
}
