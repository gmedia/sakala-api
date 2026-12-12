<?php

declare(strict_types=1);

use App\Data\ApiToken\NewApiTokenData;
use App\Enums\ApiTokenScope;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonInterface;

/** Turns personal access tokens on (SAKALA_API_TOKENS_ENABLED). */
function enableApiTokens(): void
{
    config()->set('sakala.api_tokens.enabled', true);
}

/**
 * A token row written directly, the way CreateApiTokenAction stores one, so a
 * test can also make the rows the action never makes: expired, without a
 * workspace (legacy), or without an expiry. `$workspace` defaults to the
 * user's personal workspace; pass false for none.
 *
 * @param  list<ApiTokenScope>|null  $scopes  every scope when null
 */
function issueApiToken(
    User $user,
    Workspace|false|null $workspace = null,
    ?array $scopes = null,
    CarbonInterface|false|null $expiresAt = null,
): NewApiTokenData {
    $workspaceId = match (true) {
        $workspace === false => null,
        $workspace instanceof Workspace => $workspace->id,
        default => $user->personalWorkspace()->value('id'),
    };

    $plainText = $user->generateTokenString();

    /** @var PersonalAccessToken $token */
    $token = $user->tokens()->create([
        'name' => 'cli',
        'token' => hash('sha256', $plainText),
        'abilities' => ApiTokenScope::toAbilities($scopes ?? ApiTokenScope::cases()),
        'expires_at' => $expiresAt === false ? null : ($expiresAt ?? now()->addDays(30)),
        'workspace_id' => $workspaceId,
    ]);

    return new NewApiTokenData($token, $plainText);
}
