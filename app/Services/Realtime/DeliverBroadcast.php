<?php

declare(strict_types=1);

namespace App\Services\Realtime;

use App\Exceptions\Realtime\ReverbUnavailableException;
use Closure;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Support\Facades\Log;

/**
 * Job middleware of every QueuedBroadcast. It tells two failures apart:
 *
 * - Reverb does not answer. Nobody is listening either, and the Console reads
 *   everything again once it reconnects. The broadcast waits its turn again,
 *   and is dropped once it is RETRY_FOR_SECONDS old. It never becomes a failed
 *   job: `platform:health` watches Reverb in its own check, `realtime`.
 * - Reverb answers but refuses the broadcast, for example wrong credentials
 *   or a payload that is too large. Waiting does not fix that, so it ends as a
 *   failed job and counts in the `queue` check.
 */
final readonly class DeliverBroadcast
{
    /** Longer than Reverb takes to restart. */
    public const RETRY_FOR_SECONDS = 60;

    public function __construct(
        private ?int $announcedAt,
        private ?int $worthlessAfterSeconds,
    ) {}

    /** @param  Closure(object): mixed  $next */
    public function handle(object $job, Closure $next): void
    {
        $age = $this->announcedAt === null ? null : now()->getTimestamp() - $this->announcedAt;

        if ($age !== null && $this->worthlessAfterSeconds !== null && $age > $this->worthlessAfterSeconds) {
            return;
        }

        $reverb = app(ReverbAvailability::class);

        if (! $reverb->isUsed()) {
            $next($job);

            return;
        }

        if (! $reverb->isKnownDown()) {
            try {
                $next($job);

                return;
            } catch (BroadcastException $exception) {
                if ($reverb->answers()) {
                    throw $exception;
                }

                $reverb->rememberDown();
                // Once per interval, so an outage is in the log without a line per broadcast.
                Log::warning('Reverb does not answer; broadcasts wait or are dropped.');
            }
        }

        // Without an age it was queued by a release without the backoff either:
        // its few tries would follow at once and end in a failed job.
        if ($age !== null && $age < self::RETRY_FOR_SECONDS) {
            throw new ReverbUnavailableException;
        }
    }
}
