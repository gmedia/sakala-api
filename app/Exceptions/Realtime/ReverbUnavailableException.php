<?php

declare(strict_types=1);

namespace App\Exceptions\Realtime;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/**
 * Sends a broadcast back to the queue while Reverb does not answer. Not
 * reported: every waiting broadcast throws it at each try, and platform:health
 * already watches Reverb itself.
 */
final class ReverbUnavailableException extends RuntimeException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('Reverb does not answer; the broadcast is tried again later.');
    }
}
