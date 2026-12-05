<?php

declare(strict_types=1);

namespace App\Data\Deployment;

use Carbon\CarbonInterface;

final readonly class PruneDeploymentLogsResultData
{
    public function __construct(
        public int $prunedLogsCount,
        public int $prunedEventsCount,
        public int $affectedDeploymentsCount,
        public bool $isDryRun,
        public int $retentionDays,
        public CarbonInterface $cutoffDate,
        /** Whether runtime lines followed the rolling rule (runtime log search on). */
        public bool $runtimeRolling = false,
        /** Runtime lines older than the retention, deleted or eligible. */
        public int $prunedRuntimeLogsCount = 0,
        /** Daily runtime usage rows deleted or eligible. */
        public int $prunedRuntimeUsageDaysCount = 0,
    ) {}
}
