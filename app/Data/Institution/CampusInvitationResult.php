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
        /** Accounts whose invitation was sent, before this run. */
        public int $alreadyInvited,
        /** Accounts queued by earlier runs whose email has not gone out: still in the queue, or lost with it. */
        public int $notSentYet,
        /** Accounts that objected. */
        public int $optedOut,
        /** Campus verifications the total limit still allows, after this run. */
        public int $placesLeft,
    ) {}
}
