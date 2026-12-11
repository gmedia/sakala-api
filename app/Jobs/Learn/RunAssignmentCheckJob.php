<?php

declare(strict_types=1);

namespace App\Jobs\Learn;

use App\Actions\Assignment\RunAssignmentCheckAction;
use App\Enums\AssignmentCheckTrigger;
use App\Services\Learn\AssignmentRules;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One assignment check, queued after the transaction that marked a
 * deployment succeeded (or that accepted "Periksa ulang") commits, so the
 * agent's report never waits on a participant's application and a rolled
 * back transaction checks nothing.
 */
final class RunAssignmentCheckJob implements ShouldQueueAfterCommit
{
    use Queueable;

    /** A failed check is a result, not an error; "Periksa ulang" or the next deployment checks again. */
    public int $tries = 1;

    /** The request's own limit (AssignmentRules::CHECK_TIMEOUT_SECONDS) plus room to load and record it. */
    public int $timeout = AssignmentRules::CHECK_TIMEOUT_SECONDS + self::RECORD_MARGIN_SECONDS;

    private const RECORD_MARGIN_SECONDS = 5;

    /**
     * 0 for the first try; a check after a deploy tries again
     * (AssignmentRules::DEPLOY_CHECK_RETRY_DELAYS_SECONDS). A declared
     * default, not a promoted parameter: a job queued before this property
     * existed is unserialized without it and must read 0.
     */
    public int $attempt = 0;

    public function __construct(
        public readonly string $submissionId,
        public readonly string $deploymentId,
        public readonly AssignmentCheckTrigger $trigger,
        int $attempt = 0,
    ) {
        $this->attempt = $attempt;
        // `sakala.learn.check_queue`: hosted keeps checks apart from email (docs/CONFIGURATION.md).
        $this->onQueue((string) config('sakala.learn.check_queue', 'default'));
    }

    public function handle(RunAssignmentCheckAction $action): void
    {
        $action->handle($this->submissionId, $this->deploymentId, $this->trigger, $this->attempt);
    }
}
