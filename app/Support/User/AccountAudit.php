<?php

declare(strict_types=1);

namespace App\Support\User;

use App\Models\AuditEvent;
use App\Models\User;

/**
 * Changes of an account's email and password in `audit_events`, about and by
 * the account itself: whoever holds the session or the link acts as it. Never
 * an address, a password, or a hash of either, and never an IP address or user
 * agent: only admin actions keep those in the audit trail. Written in the
 * transaction of the change.
 */
final class AccountAudit
{
    /** Asked for only; the address changes with EMAIL_CHANGED, if ever. */
    public const string EMAIL_CHANGE_REQUESTED = 'account.email_change_requested';

    public const string EMAIL_CHANGED = 'account.email_changed';

    /** By a signed-in session. Metadata `first_password`: the account had none before. */
    public const string PASSWORD_CHANGED = 'account.password_changed';

    /** Through the link sent to the mailbox. */
    public const string PASSWORD_RESET = 'account.password_reset';

    /** @param  array<string, bool>  $metadata */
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
