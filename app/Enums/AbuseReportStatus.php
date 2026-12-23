<?php

declare(strict_types=1);

namespace App\Enums;

/** Where an abuse report stands. A closed report never opens again. */
enum AbuseReportStatus: string
{
    /** Nobody has looked at it yet. */
    case New = 'new';

    /** An admin is working on it. */
    case Triaging = 'triaging';

    /** Closed: something was done about it. */
    case Actioned = 'actioned';

    /** Closed: nothing had to be done. */
    case Dismissed = 'dismissed';

    /** Closed: another report covers it. */
    case Duplicate = 'duplicate';

    /** @return list<self> */
    public static function open(): array
    {
        return [self::New, self::Triaging];
    }

    public function isOpen(): bool
    {
        return in_array($this, self::open(), true);
    }
}
