<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Workspace;

use App\Enums\WorkspaceRole;
use App\Models\UserTwoFactor;
use App\Models\WorkspaceMember;
use App\Services\Auth\TwoFactorPolicy;
use App\Support\User\AvatarUrlResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin WorkspaceMember
 *
 * @property WorkspaceMember $resource
 */
final class WorkspaceMemberResource extends JsonResource
{
    /** @var list<string> What forOwner() reads, without the secret. */
    public const array OWNER_RELATIONS = ['user', 'user.'.UserTwoFactor::STATUS_RELATION];

    private bool $forOwner = false;

    /**
     * Owners invite by email, so they see the members' addresses, and decide
     * about two-factor authentication, so they see who has it; others see
     * neither. Needs `user.twoFactor` (OWNER_RELATIONS).
     */
    public function forOwner(bool $forOwner): self
    {
        $this->forOwner = $forOwner;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $user = $this->resource->user;

        return [
            /** The membership ID used by PATCH and DELETE on members. */
            'id' => $this->resource->id,
            'role' => $this->resource->role->value,
            'joined_at' => $this->resource->created_at?->toAtomString(),
            /** @var array{id: int, name: string, username: string, avatar_url: string|null, email?: string, two_factor_enabled?: bool} */
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'avatar_url' => app(AvatarUrlResolver::class)->resolve($user),
                ...($this->forOwner ? ['email' => $user->email] : []),
                // Only where members can enrol; the design's privacy delta covers it.
                ...($this->forOwner && TwoFactorPolicy::enabled() ? ['two_factor_enabled' => $user->twoFactor?->isConfirmed() === true] : []),
            ],
        ];
    }

    /** The caller's role that forOwner() is for. */
    public static function isOwner(?WorkspaceRole $viewerRole): bool
    {
        return $viewerRole === WorkspaceRole::Owner;
    }
}
