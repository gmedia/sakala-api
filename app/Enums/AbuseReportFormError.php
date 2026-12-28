<?php

declare(strict_types=1);

namespace App\Enums;

/** Why the public report form came back, in the `error` query parameter of the form page. */
enum AbuseReportFormError: string
{
    /** A field is missing or invalid; `fields` names which. */
    case Invalid = 'invalid';

    /** The Turnstile check is missing or did not pass. */
    case Captcha = 'captcha';

    /** Too many reports from this address in the last hour. */
    case RateLimited = 'rate_limited';

    /** The report could not be checked or kept now. The page names the abuse mailbox instead. */
    case Unavailable = 'unavailable';
}
