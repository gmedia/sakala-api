<?php

declare(strict_types=1);

namespace App\Support\ApiToken;

use App\Enums\ApiTokenScope;
use App\Models\AuditEvent;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Support\Admin\AdminAudit;

/**
 * Personal access token lifecycle in `audit_events` (api #130). Metadata
 * holds the token's name, scopes, workspace, expiry, owner, and a reason;
 * never the plaintext or its hash, and never an IP address or user agent:
 * only admin actions keep those in the audit trail.
 */
final class ApiTokenAudit
{
    public const CREATED = 'api_token.created';

    public const REGENERATED = 'api_token.regenerated';

    public const REVOKED = 'api_token.revoked';

    /** Every token of one account at once; the subject is the account, `count` how many went. */
    public const REVOKED_ALL = 'api_token.revoked_all';

    /**
     * A change made through the token API (RecordApiTokenAction): once per
     * successful non-GET request, subject the token; metadata `token_id`,
     * `route`, `project_id`, `deployment_id`, `variable_key`. Reads are not
     * recorded.
     */
    public const USED = 'api_token.used';

    /** `reason`: the token's owner did it in the Console. */
    public const REASON_USER = 'user';

    /** `reason`: the token revoked itself (DELETE /api/token/v1/token, PR C). */
    public const REASON_SELF = 'self';

    /** `reason`: its owner left or was removed from the token's workspace. */
    public const REASON_MEMBERSHIP_ENDED = 'membership_ended';

    /** `reason` of REVOKED_ALL after a password change. */
    public const REASON_PASSWORD_CHANGED = 'password_changed';

    /** `reason` of REVOKED_ALL after a password reset. */
    public const REASON_PASSWORD_RESET = 'password_reset';

    /** `reason` of REVOKED_ALL after two-factor authentication was turned off. */
    public const REASON_TWO_FACTOR_DISABLED = 'two_factor_disabled';

    /** `reason` of REVOKED_ALL after an admin, or an operator on the server, reset two-factor authentication. */
    public const REASON_TWO_FACTOR_RESET = 'two_factor_reset';

    /** `reason` of REVOKED_ALL when the account is deleted. */
    public const REASON_ACCOUNT_DELETED = 'account_deleted';

    /**
     * @param  array<string, mixed>  $metadata
     */
    public static function record(?User $actor, string $action, PersonalAccessToken $token, string $reason, array $metadata = []): void
    {
        AuditEvent::query()->create([
            'actor_type' => $actor !== null ? User::class : AuditEvent::SYSTEM_ACTOR_TYPE,
            'actor_id' => $actor !== null ? (string) $actor->id : null,
            'action' => $action,
            'subject_type' => PersonalAccessToken::class,
            'subject_id' => (string) $token->id,
            'metadata' => [
                'user_id' => (int) $token->tokenable_id,
                'name' => $token->name,
                'scopes' => array_map(static fn (ApiTokenScope $scope): string => $scope->value, $token->scopes()),
                'workspace_id' => $token->workspace_id,
                'expires_at' => $token->expires_at?->toAtomString(),
                'reason' => $reason,
                ...$metadata,
            ],
        ]);
    }

    /**
     * @param  array{project_id: string|null, deployment_id: string|null, variable_key: string|null}  $subject
     */
    public static function recordUse(User $actor, PersonalAccessToken $token, string $route, array $subject): void
    {
        AuditEvent::query()->create([
            'actor_type' => User::class,
            'actor_id' => (string) $actor->id,
            'action' => self::USED,
            'subject_type' => PersonalAccessToken::class,
            'subject_id' => (string) $token->id,
            'metadata' => [
                'token_id' => $token->id,
                'workspace_id' => $token->workspace_id,
                'route' => $route,
                ...$subject,
            ],
        ]);
    }

    /** @param  User|null  $actor  null for an operator's Artisan command, as in AdminAudit::recordFromConsole() */
    public static function recordRevokedAll(?User $actor, User $owner, int $count, string $reason): void
    {
        AuditEvent::query()->create([
            'actor_type' => $actor !== null ? User::class : AuditEvent::SYSTEM_ACTOR_TYPE,
            'actor_id' => $actor !== null ? (string) $actor->id : AdminAudit::CONSOLE_ACTOR_ID,
            'action' => self::REVOKED_ALL,
            'subject_type' => User::class,
            'subject_id' => (string) $owner->id,
            'metadata' => [
                'count' => $count,
                'reason' => $reason,
            ],
        ]);
    }
}
