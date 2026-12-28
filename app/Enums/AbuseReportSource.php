<?php

declare(strict_types=1);

namespace App\Enums;

/** Where an abuse report came from. */
enum AbuseReportSource: string
{
    /** The form on the public site (`POST public/abuse-reports`). */
    case PublicForm = 'public_form';

    /** A message to the abuse mailbox, typed in by an admin. */
    case Email = 'email';

    /** Something an admin found. */
    case Admin = 'admin';

    /** Outbound connections that look like scanning or proxying (EgressClassifier). */
    case DetectorEgress = 'detector_egress';

    /** CPU use that looks like mining (`abuse:detect-cpu`). */
    case DetectorCpu = 'detector_cpu';

    /** An owner or member objects to a suspension (`POST app/projects/{project}/appeals`). */
    case Appeal = 'appeal';

    /**
     * Sources written by a machine. They have at most one open report per
     * project and category (a partial unique index), which a repeated
     * finding updates.
     *
     * @return list<self>
     */
    public static function detectors(): array
    {
        return [self::DetectorEgress, self::DetectorCpu];
    }

    /**
     * What an admin may choose when typing in a report.
     *
     * @return list<self>
     */
    public static function recordable(): array
    {
        return [self::Email, self::Admin];
    }

    public function isDetector(): bool
    {
        return in_array($this, self::detectors(), true);
    }
}
