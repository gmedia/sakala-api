<?php

declare(strict_types=1);

namespace App\Enums;

enum TurnstileOutcome
{
    case Passed;

    /** Cloudflare says this token is wrong, expired, or already used. */
    case Refused;

    /** No answer about the token: not set up, wrong secret, or Cloudflare out of reach. */
    case Unavailable;
}
