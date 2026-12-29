<?php

declare(strict_types=1);

namespace App\Enums;

/** What applying a login email's verification did (VerifyEmailAction). */
enum EmailVerificationOutcome
{
    /** The address went from unverified to verified now. */
    case Verified;

    /** It was verified already; nothing changed. */
    case AlreadyVerified;

    /** No such account, or its email is another one now. */
    case Invalid;
}
