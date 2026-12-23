<?php

declare(strict_types=1);

namespace App\Actions\ApiToken;

use App\Data\ApiToken\NewApiTokenData;
use App\Exceptions\ApiToken\ApiTokenLimitExceededException;
use App\Exceptions\TwoFactor\WorkspaceTwoFactorRequiredException;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\ApiToken\ApiTokenPolicy;
use App\Support\ApiToken\ApiTokenAudit;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Gives one of the user's tokens a new plaintext on the same row (api #130):
 * the old one stops working at once. Name, scopes, and workspace stay; the
 * expiry restarts from now with the token's lifetime (the allowed option at
 * or below it) unless `$expiresInDays` picks another, `created_at` becomes
 * now, and the last use is cleared because it belonged to the old secret.
 *
 * Takes the same locks as creating one. A token of a workspace the user is
 * no longer a member of answers 404, like one that does not exist; an
 * expired token counts toward the per-user limit again once regenerated.
 */
final class RegenerateApiTokenAction
{
    public function __construct(
        private readonly ApiTokenPolicy $policy,
    ) {}

    /**
     * @param  User  $user  the instance the guard signed the request in with, not a re-read one
     *
     * @throws AuthenticationException
     * @throws WorkspaceTwoFactorRequiredException
     * @throws ApiTokenLimitExceededException
     * @throws ModelNotFoundException<PersonalAccessToken>
     * @throws ValidationException
     */
    public function handle(User $user, int $tokenId, ?int $expiresInDays = null): NewApiTokenData
    {
        if ($expiresInDays !== null && ! in_array($expiresInDays, $this->policy->expiryDaysOptions(), true)) {
            throw ValidationException::withMessages(['expires_in_days' => 'Masa berlaku token tidak tersedia.']);
        }

        return DB::transaction(function () use ($user, $tokenId, $expiresInDays): NewApiTokenData {
            ApiTokenLocks::lockOwner($user);

            // The workspace before the token row, in the order a member
            // removal takes them (workspace FOR UPDATE, then deleting the
            // token): the other way round the two would deadlock. A token's
            // workspace never changes, so reading it unlocked first is safe.
            $workspaceId = PersonalAccessToken::query()->ownedBy($user)->whereKey($tokenId)->value('workspace_id');

            if (! is_string($workspaceId) || ApiTokenLocks::lockedRoleIn($user, $workspaceId) === null) {
                throw (new ModelNotFoundException)->setModel(PersonalAccessToken::class, [$tokenId]);
            }

            ApiTokenLocks::ensureTwoFactorIn($user, $workspaceId);

            /** @var PersonalAccessToken $token */
            $token = PersonalAccessToken::query()->ownedBy($user)->whereKey($tokenId)->lockForUpdate()->firstOrFail();

            if ($token->isExpired()) {
                ApiTokenLocks::ensureRoomFor($user, $this->policy, except: $token->id);
            }

            $days = $expiresInDays ?? $this->policy->nearestAllowedDays($this->lifetimeDays($token));
            $plainText = $user->generateTokenString();
            $now = now();

            $token->forceFill([
                'token' => hash('sha256', $plainText),
                'created_at' => $now,
                'expires_at' => $now->copy()->addDays($days),
                'last_used_at' => null,
                'last_used_ip' => null,
                'last_used_user_agent' => null,
            ])->save();

            ApiTokenAudit::record($user, ApiTokenAudit::REGENERATED, $token, ApiTokenAudit::REASON_USER);

            return new NewApiTokenData($token->load('workspace'), $plainText);
        });
    }

    /** The lifetime the token was given, in whole days, rounded. */
    private function lifetimeDays(PersonalAccessToken $token): int
    {
        if ($token->created_at === null || $token->expires_at === null) {
            return $this->policy->defaultExpiryDays();
        }

        return (int) round($token->created_at->diffInDays($token->expires_at, absolute: true));
    }
}
