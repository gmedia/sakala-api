<?php

declare(strict_types=1);

namespace App\Data\Deployment;

use App\Models\DeploymentLog;
use Illuminate\Contracts\Pagination\CursorPaginator;

/** One page of a runtime log search, with the window it covered and today's budget use. */
final readonly class RuntimeLogSearchResultData
{
    /**
     * @param  CursorPaginator<int, DeploymentLog>  $lines
     */
    public function __construct(
        public CursorPaginator $lines,
        public RuntimeLogWindowData $window,
        public int $retentionDays,
        /** Today's UTC day, `YYYY-MM-DD`. */
        public string $day,
        public int $limitBytes,
        public int $usedBytes,
        public int $droppedLines,
    ) {}
}
