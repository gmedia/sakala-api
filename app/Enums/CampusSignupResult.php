<?php

declare(strict_types=1);

namespace App\Enums;

/** What became of the campus verification the confirmation page announced (ADR-025). */
enum CampusSignupResult: string
{
    /** The address is verified as campus email of the account. */
    case Verified = 'verified';
    /** It is not, for example because the total limit filled up meanwhile. The email itself is verified. */
    case Refused = 'refused';
}
