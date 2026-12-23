<?php

declare(strict_types=1);

namespace App\Enums;

enum UsageReconciliationStatus: string
{
    case Ok = 'ok';

    /** The two sides differ by more than the accepted variance. */
    case Over = 'over';

    /** Too little of the day was seen, or not precisely enough, to compare. */
    case Incomplete = 'incomplete';
}
