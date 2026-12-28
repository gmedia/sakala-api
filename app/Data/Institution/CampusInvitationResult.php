<?php

declare(strict_types=1);

namespace App\Data\Institution;

/** What one run of `institutions:invite-campus-accounts` did, or would do with `--dry-run`. */
final readonly class CampusInvitationResult
{
    public function __construct(
        /** Accounts that get the invitation, before this run. */
        public int $waiting,
        /** Emails this run queued; 0 on a dry run. */
        public int $queued,
        /** Accounts invited by earlier runs. */
        public int $alreadyInvited,
        /** Accounts that objected. */
        public int $optedOut,
        /** Campus verifications the total limit still allows, after this run. */
        public int $placesLeft,
    ) {}
}
