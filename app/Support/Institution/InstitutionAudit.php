<?php

declare(strict_types=1);

namespace App\Support\Institution;

use App\Models\AuditEvent;
use App\Models\InstitutionVerification;
use App\Models\User;

/**
 * Campus verification events (ADR-025), recorded with the account ID, the
 * institution domain, and the status: never the email address.
 */
final class InstitutionAudit
{
    public const REQUESTED = 'institution_verification.requested';

    public const VERIFIED = 'institution_verification.verified';

    public const CODE_REJECTED = 'institution_verification.code_rejected';

    public const RELEASED = 'institution_verification.released';

    public const GRACE_STARTED = 'institution_verification.grace_started';

    public const EXPIRED = 'institution_verification.expired';

    public const REVOKED = 'institution_verification.revoked';

    public const REMINDED = 'institution_verification.reminded';

    public const RECLAIM_ALLOWED = 'institution_verification.reclaim_allowed';

    /** @param  array<string, mixed>  $metadata */
    public static function record(?User $actor, string $action, InstitutionVerification $claim, array $metadata = []): void
    {
        AuditEvent::query()->create([
            'actor_type' => $actor !== null ? User::class : 'system',
            'actor_id' => $actor !== null ? (string) $actor->id : null,
            'action' => $action,
            'subject_type' => InstitutionVerification::class,
            'subject_id' => $claim->id,
            'ip_address' => $actor !== null ? request()->ip() : null,
            'user_agent' => $actor !== null ? request()->userAgent() : null,
            'metadata' => [
                'user_id' => $claim->user_id,
                'institution_domain' => $claim->institution_domain,
                'status' => $claim->status->value,
                ...$metadata,
            ],
        ]);
    }
}
