<?php

declare(strict_types=1);

namespace App\Data\Institution;

use App\Models\InstitutionVerification;
use App\Models\Workspace;

/** What `GET auth/institution-verification` answers (ADR-025). */
final readonly class CampusVerificationStatusData
{
    /** @param  array<string, string>  $institutionNames  Domain => display name, for the claims below. */
    public function __construct(
        /** The newest claim that is or was in force: verified, grace, expired, or revoked. */
        public ?InstitutionVerification $current,
        /** The claim waiting for its code. */
        public ?InstitutionVerification $pending,
        public Workspace $personalWorkspace,
        public array $institutionNames,
        /** What verifying the account's own email would give; null when that is not worth offering. */
        public ?CampusOfferData $accountEmailOffer,
    ) {}
}
