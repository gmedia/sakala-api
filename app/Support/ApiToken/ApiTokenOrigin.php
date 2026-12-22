<?php

declare(strict_types=1);

namespace App\Support\ApiToken;

use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Support\Runtime\RuntimeFeatures;

/**
 * Remembers that a request came in with a personal access token, for work that
 * runs later (api #130). A token is attached only to the user instance of its
 * own request; deferred work reads the requester again from the database,
 * where isAdmin() would be true again for an admin. So the request records
 * the token's ID (`deployments.requested_via_token_id`,
 * `database_attachments.deploy_requested_via_token_id`, `requested_via_token_id`
 * in a rotation command's request context), and the deferred work acts as
 * that token again with actAs(): bound to its workspace, never an admin.
 *
 * Fails closed: once the token is revoked, deleted, or expired, or
 * SAKALA_API_TOKENS_ENABLED is off, the work acts as a token bound to nothing, and every policy refuses it.
 */
final class ApiTokenOrigin
{
    /** Request context key of the token ID, for commands that keep their requester there. */
    public const CONTEXT_KEY = 'requested_via_token_id';

    /** The ID of the personal access token the user is acting through, or null for a session or no request. */
    public static function idOf(?User $user): ?int
    {
        $token = $user?->currentAccessToken();

        return $token instanceof PersonalAccessToken && $token->exists ? (int) $token->getKey() : null;
    }

    /**
     * The requester as deferred work should act: unchanged without a token
     * origin, else a copy acting through that token, or through an empty
     * token bound to no workspace when it is gone or expired, or tokens are off.
     */
    public static function actAs(?User $user, ?int $tokenId): ?User
    {
        if ($user === null || $tokenId === null) {
            return $user;
        }

        $token = PersonalAccessToken::query()->ownedBy($user)->whereKey($tokenId)->first();

        if ($token === null || $token->isExpired() || ! RuntimeFeatures::apiTokensEnabled()) {
            $token = new PersonalAccessToken;
        }

        $acting = clone $user;
        $acting->withAccessToken($token);

        return $acting;
    }

    /**
     * The token ID a rotation command's request context recorded; null when it was a session.
     *
     * @param  array<string, mixed>|null  $context
     */
    public static function fromContext(?array $context): ?int
    {
        $id = $context[self::CONTEXT_KEY] ?? null;

        return is_int($id) ? $id : null;
    }
}
