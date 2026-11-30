<?php

declare(strict_types=1);

namespace App\Enums;

/** Why a CSV roster file cannot be read at all (`CLASSROOM_ROSTER_INVALID`). */
enum ClassroomRosterInvalidReason: string
{
    /** Not UTF-8. Excel's "CSV UTF-8" works; other encodings do not. */
    case Encoding = 'encoding';

    /** No header row with `nama` and `email` columns, separated by commas or semicolons. */
    case Header = 'header';

    /** A header and no rows. */
    case Empty = 'empty';

    /** More than 200 rows. */
    case TooManyRows = 'too_many_rows';
}
