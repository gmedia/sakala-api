<?php

declare(strict_types=1);

namespace App\Enums;

/** How an appeal against a suspension ended. */
enum AppealDecision: string
{
    /** The suspension was lifted, from the appeal or from the project page. */
    case Lifted = 'lifted';

    /** The suspension stands. */
    case Upheld = 'upheld';

    /** The project was deleted before anyone decided. */
    case Withdrawn = 'withdrawn';

    /** Where that leaves the row in the queue. */
    public function reportStatus(): AbuseReportStatus
    {
        return $this === self::Lifted ? AbuseReportStatus::Actioned : AbuseReportStatus::Dismissed;
    }

    public function eventType(): AbuseReportEventType
    {
        return match ($this) {
            self::Lifted => AbuseReportEventType::AppealLifted,
            self::Upheld => AbuseReportEventType::AppealUpheld,
            self::Withdrawn => AbuseReportEventType::AppealWithdrawn,
        };
    }
}
