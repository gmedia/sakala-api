<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where a campus email claim stands (ADR-025). One account holds at most one
 * `pending` and one active (`verified` or `grace`) claim; an address is active
 * on at most one account. Both rules are partial unique indexes.
 */
enum InstitutionVerificationStatus: string
{
    /** A code was asked for and not confirmed yet. The address is not held. */
    case Pending = 'pending';

    /** Confirmed; the campus profile applies until `verified_until` (12 months). */
    case Verified = 'verified';

    /**
     * Past `verified_until`, or released by the user: the profile still applies
     * until `grace_ends_at` (30 days), and the address stays held.
     */
    case Grace = 'grace';

    /** The grace period ended: the profile was released and the address cleared. */
    case Expired = 'expired';

    /** Replaced by a newer claim of the same account in the same transaction. */
    case Released = 'released';

    /** Ended by an admin, without grace. */
    case Revoked = 'revoked';

    /**
     * Statuses that hold the address and grant the profile, and count toward
     * `SAKALA_CAMPUS_VERIFICATION_MAX_ACTIVE`.
     *
     * @return list<self>
     */
    public static function activeCases(): array
    {
        return [self::Verified, self::Grace];
    }

    /** @return list<string> */
    public static function activeValues(): array
    {
        return array_map(static fn (self $status): string => $status->value, self::activeCases());
    }

    public function isActive(): bool
    {
        return in_array($this, self::activeCases(), true);
    }
}
