<?php

declare(strict_types=1);

namespace App\Enums;

/** How one legal document stands with one account. */
enum LegalDocumentStatus: string
{
    /** The version in force waits for the account's agreement. */
    case NeedsAgreement = 'needs_agreement';

    /** The version in force is newer than the one on record, or nothing is on record yet, and it asks for nothing. */
    case Changed = 'changed';

    /** The version in force is on record. */
    case Current = 'current';
}
