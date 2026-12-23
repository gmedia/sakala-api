<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\User;
use App\Models\UserTwoFactor;
use App\Support\User\AvatarUrlResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An account as admins see it. Never carries the password hash, remember
 * token, OAuth tokens, or notification settings, and of two-factor
 * authentication only whether it is on and since when.
 *
 * @mixin User
 *
 * @property User $resource
 */
final class AdminUserResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        // A list loads it for the whole page (GetAdminUserCollectionAction).
        $user = $this->resource->loadMissing(UserTwoFactor::STATUS_RELATION);

        return [
            'id' => $user->id,
            'name' => $user->name,
            'username' => $user->username,
            'email' => $user->email,
            /** @var string|null */
            'avatar_url' => app(AvatarUrlResolver::class)->resolve($user),
            /** `user` or `admin`. */
            'role' => $user->role->value,
            'email_verified' => $user->email_verified_at !== null,
            'email_verified_at' => $user->email_verified_at?->toAtomString(),
            /**
             * The answer to the onboarding question about where they heard of Sakala, or null.
             *
             * @var string|null
             */
            'onboarding_source' => $user->onboarding_source?->value,
            'onboarding_completed_at' => $user->onboarding_completed_at?->toAtomString(),
            'last_login_at' => $user->last_login_at?->toAtomString(),
            /** @var bool Whether signing in needs a second factor. */
            'two_factor_enabled' => $user->twoFactor?->isConfirmed() === true,
            /** @var string|null Since when, or null while it is off. */
            'two_factor_enabled_at' => $user->twoFactor?->confirmed_at?->toAtomString(),
            /**
             * The per-user cap on owned teams set by an admin, or null for the configured default.
             */
            'max_owned_teams' => $user->max_owned_teams,
            /**
             * Projects this user created, in any workspace.
             *
             * @var int|null
             */
            'created_projects_count' => $this->whenCounted('projects'),
            'created_at' => $user->created_at?->toAtomString(),
        ];
    }
}
