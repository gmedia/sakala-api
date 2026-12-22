<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\Token;

use App\Enums\ApiTokenScope;
use App\Enums\WorkspaceRole;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The token a request was made with (GET /api/token/v1/token): what a client
 * shows after logging in. Only an authenticated token gets here, so the
 * workspace, the role, and the expiry are never null. Never the plaintext or
 * its hash, and not the last-used IP address: that stays in the Console.
 *
 * @property PersonalAccessToken $resource
 */
final class CurrentApiTokenResource extends JsonResource
{
    public function __construct(PersonalAccessToken $token, private readonly User $user, private readonly Workspace $workspace, private readonly WorkspaceRole $role)
    {
        parent::__construct($token);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $token = $this->resource;
        $scopes = $token->scopes();

        return [
            /** The token's ID, as listed in the Console. */
            'id' => $token->id,
            /** The name its owner gave it in the Console. */
            'name' => $token->name,
            /** @var list<ApiTokenScope> */
            'scopes' => $scopes,
            /**
             * Scopes the owner's current role no longer allows, for example `deploy` after a demotion to viewer:
             * requests that need them are refused with 403. Empty when every scope still works.
             *
             * @var list<ApiTokenScope>
             */
            'inactive_scopes' => ApiTokenScope::notAllowedFor($scopes, $this->role),
            /**
             * The only workspace the token reaches, and the owner's current role there.
             *
             * @var array{id: string, name: string, slug: string, role: WorkspaceRole}
             */
            'workspace' => [
                'id' => $this->workspace->id,
                'name' => $this->workspace->name,
                'slug' => $this->workspace->slug,
                'role' => $this->role,
            ],
            /**
             * The account the token belongs to.
             *
             * @var array{id: int, username: string, name: string}
             */
            'user' => [
                'id' => $this->user->id,
                'username' => $this->user->username,
                'name' => $this->user->name,
            ],
            /**
             * When the token stops working (ISO 8601, UTC).
             *
             * @var string
             */
            'expires_at' => $token->expires_at?->toAtomString(),
            /**
             * When the token was created, or last regenerated (ISO 8601, UTC).
             *
             * @var string
             */
            'created_at' => $token->created_at?->toAtomString(),
        ];
    }
}
