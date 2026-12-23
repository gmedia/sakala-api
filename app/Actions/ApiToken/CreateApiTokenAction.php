<?php

declare(strict_types=1);

namespace App\Actions\ApiToken;

use App\Data\ApiToken\CreateApiTokenData;
use App\Data\ApiToken\NewApiTokenData;
use App\Enums\ApiTokenScope;
use App\Exceptions\ApiToken\ApiTokenLimitExceededException;
use App\Exceptions\ApiToken\ApiTokenScopeNotAllowedException;
use App\Exceptions\TwoFactor\WorkspaceTwoFactorRequiredException;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Notifications\Account\ApiTokenCreatedNotification;
use App\Services\ApiToken\ApiTokenPolicy;
use App\Support\ApiToken\ApiTokenAudit;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates a personal access token bound to one workspace (api #130). The
 * plaintext is `skl_pat_` + 40 random characters + a crc32b checksum
 * (Sanctum's generator); only its SHA-256 is stored, and it is returned once,
 * without Sanctum's `id|` part. The account is told in-app, and by email
 * while email delivery is on.
 *
 * Refused, under the locks of ApiTokenLocks: a workspace the user is not a
 * member of (422 on `workspace_id`), a scope above their current role there
 * (API_TOKEN_SCOPE_NOT_ALLOWED), a workspace that requires two-factor
 * authentication the user has not turned on, and an 11th unexpired token
 * (API_TOKEN_LIMIT_EXCEEDED).
 */
final class CreateApiTokenAction
{
    public function __construct(
        private readonly ApiTokenPolicy $policy,
    ) {}

    /**
     * @param  User  $user  the instance the guard signed the request in with, not a re-read one
     *
     * @throws AuthenticationException
     * @throws WorkspaceTwoFactorRequiredException
     * @throws ApiTokenScopeNotAllowedException
     * @throws ApiTokenLimitExceededException
     * @throws ValidationException
     */
    public function handle(User $user, CreateApiTokenData $data): NewApiTokenData
    {
        if (! in_array($data->expiresInDays, $this->policy->expiryDaysOptions(), true)) {
            throw ValidationException::withMessages(['expires_in_days' => 'Masa berlaku token tidak tersedia.']);
        }

        $created = DB::transaction(function () use ($user, $data): NewApiTokenData {
            ApiTokenLocks::lockOwner($user);

            $role = ApiTokenLocks::lockedRoleIn($user, $data->workspaceId);

            if ($role === null) {
                throw ValidationException::withMessages(['workspace_id' => 'Workspace tidak ditemukan.']);
            }

            ApiTokenLocks::ensureTwoFactorIn($user, $data->workspaceId);

            $refused = ApiTokenScope::notAllowedFor($data->scopes, $role);

            if ($refused !== []) {
                throw new ApiTokenScopeNotAllowedException($refused, $role);
            }

            ApiTokenLocks::ensureRoomFor($user, $this->policy);

            $plainText = $user->generateTokenString();

            /** @var PersonalAccessToken $token */
            $token = $user->tokens()->create([
                'name' => $data->name,
                'token' => hash('sha256', $plainText),
                'abilities' => ApiTokenScope::toAbilities($data->scopes),
                'expires_at' => now()->addDays($data->expiresInDays),
                'workspace_id' => $data->workspaceId,
            ]);

            ApiTokenAudit::record($user, ApiTokenAudit::CREATED, $token, ApiTokenAudit::REASON_USER);

            return new NewApiTokenData($token->load('workspace'), $plainText);
        });

        $user->notify(new ApiTokenCreatedNotification(
            $created->token->name,
            (string) $created->token->workspace?->name,
            $created->token->expires_at ?? now(),
        ));

        return $created;
    }
}
