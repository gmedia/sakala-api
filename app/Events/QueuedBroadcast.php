<?php

declare(strict_types=1);

namespace App\Events;

use App\Services\Realtime\DeliverBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Base of every broadcast (ArchitectureTest keeps it that way).
 *
 * Queued once the transaction that wrote it commits. What it announces is
 * already stored and readable through the API, so a queue that cannot take
 * the broadcast is reported and never fails the deployment write or the
 * agent's report, nor stops the commit's other callbacks (notifications,
 * Learn checks) from running.
 *
 * Every control plane deploy restarts Reverb, so a broadcast that fails is
 * tried again for about a minute, in between other jobs. What happens after
 * that is up to DeliverBroadcast.
 */
abstract class QueuedBroadcast implements ShouldBroadcast, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable;

    /** The first try and one after each backoff. */
    public int $tries = 5;

    /**
     * Together longer than DeliverBroadcast::RETRY_FOR_SECONDS, so that during
     * an outage the last try drops the broadcast instead of failing the job.
     *
     * @var list<int>
     */
    public array $backoff = [5, 10, 20, 30];

    /** Null on a broadcast queued by a release that did not record it. */
    protected ?int $announcedAt = null;

    public function __construct()
    {
        $this->announcedAt = now()->getTimestamp();
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new DeliverBroadcast($this->announcedAt, $this->worthlessAfterSeconds())];
    }

    /**
     * The age at which this broadcast is no longer sent, also when Reverb is
     * fine. Null when it still helps an open page however late it arrives.
     */
    protected function worthlessAfterSeconds(): ?int
    {
        return null;
    }
}
