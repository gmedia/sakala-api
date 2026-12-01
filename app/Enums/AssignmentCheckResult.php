<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What GET <project URL><check_path> answered (ADR-026, decision 8). A
 * technical state, never a grade.
 */
enum AssignmentCheckResult: string
{
    /** Answered 2xx within the time limit. */
    case Passed = 'passed';

    /** Answered, but not 2xx (a redirect included); `http_status` says what. */
    case Failed = 'failed';

    /** No answer: connection refused, timeout, DNS, or TLS failure. */
    case Unreachable = 'unreachable';
}
