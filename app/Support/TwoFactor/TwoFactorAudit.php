<?php

declare(strict_types=1);

namespace App\Support\TwoFactor;

use App\Models\AuditEvent;
use App\Models\User;

/**
 * Two-factor changes in `audit_events`, about and by the account itself.
 * Never a secret or a code, and never an IP address or user agent: only
 * admin actions keep those in the audit trail.
 */
final class TwoFactorAudit
{
    public const string ENABLED = 'two_factor.enabled';

    public const string DISABLED = 'two_factor.disabled';

    public const string RECOVERY_CODES_REGENERATED = 'two_factor.recovery_codes_regenerated';

    /** Metadata `remaining`: unused codes left. */
    public const string RECOVERY_CODE_USED = 'two_factor.recovery_code_used';

    /** @param  array<string, int>  $metadata */
    public static function record(User $user, string $action, array $metadata = []): void
    {
        AuditEvent::query()->create([
            'actor_type' => User::class,
            'actor_id' => (string) $user->id,
            'action' => $action,
            'subject_type' => User::class,
            'subject_id' => (string) $user->id,
            'metadata' => $metadata,
        ]);
    }
}
