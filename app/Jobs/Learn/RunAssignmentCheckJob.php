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

    /** The request's own limit plus room to record it. */
    public int $timeout = AssignmentRules::CHECK_TIMEOUT_SECONDS + 20;

    public function __construct(
        public readonly string $submissionId,
        public readonly string $deploymentId,
        public readonly AssignmentCheckTrigger $trigger,
    ) {}

    public function handle(RunAssignmentCheckAction $action): void
    {
        $action->handle($this->submissionId, $this->deploymentId, $this->trigger);
    }
}
