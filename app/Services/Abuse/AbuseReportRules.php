<?php

declare(strict_types=1);

namespace App\Services\Abuse;

/** The flag and the fixed rules of abuse reports (docs/ABUSE.md). */
final class AbuseReportRules
{
    /** Months a closed report is kept (`abuse:prune`). The privacy notice names it, so it is not a setting. */
    public const RETENTION_MONTHS = 12;

    /** Reports per hour from one address through the public form. */
    public const DEFAULT_REPORTS_PER_HOUR = 5;

    /**
     * Acknowledgement emails per day to one address. Anyone can type any
     * address in the form, so it must not be a way to fill someone's inbox.
     */
    public const ACKNOWLEDGEMENTS_PER_DAY = 3;

    public const MAX_URL_LENGTH = 2048;

    public const MAX_DESCRIPTION_LENGTH = 5000;

    public const MAX_REPORTER_NAME_LENGTH = 100;

    public const MAX_REPORTER_EMAIL_LENGTH = 254;

    public const MAX_NOTE_LENGTH = 2000;

    public const MAX_APPEAL_LENGTH = 2000;

    /** Appeals per hour from one account, whatever the project. */
    public const DEFAULT_APPEALS_PER_HOUR = 10;

    /** As the reason of every project control action. */
    public const MAX_REASON_LENGTH = 500;

    public static function enabled(): bool
    {
        return config('sakala.abuse_reports.enabled') === true;
    }
}
