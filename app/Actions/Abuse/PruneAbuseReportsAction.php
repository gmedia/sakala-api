<?php

declare(strict_types=1);

namespace App\Actions\Abuse;

use App\Enums\AbuseReportSource;
use App\Models\AbuseReport;
use App\Services\Abuse\AbuseReportRules;
use App\Services\Abuse\SuspensionOrigins;

/**
 * Deletes reports and appeals closed longer ago than the retention, with their
 * timelines. An open one is never deleted, nor a report behind a suspension
 * whose appeal is open: the admin who decides needs it.
 */
final class PruneAbuseReportsAction
{
    private const CHUNK = 500;

    public function __construct(
        private readonly SuspensionOrigins $origins,
    ) {}

    public function handle(): int
    {
        $before = now()->subMonthsNoOverflow(AbuseReportRules::RETENTION_MONTHS);
        $deleted = 0;

        do {
            // Not locked: an appeal sent within this moment, about a suspension whose report
            // is over a year old, loses the check on naming the reporter and nothing else.
            $needed = $this->neededByOpenAppeals();
            $ids = AbuseReport::query()->where('resolved_at', '<', $before)->whereKeyNot($needed)->orderBy('id')->limit(self::CHUNK)->pluck('id');
            $deleted += AbuseReport::query()->whereKey($ids)->delete();
        } while ($ids->count() === self::CHUNK);

        return $deleted;
    }

    /** @return list<string> */
    private function neededByOpenAppeals(): array
    {
        $ids = [];

        foreach (AbuseReport::query()->where('source', AbuseReportSource::Appeal)->open()->whereNotNull('project_control_request_id')->pluck('project_control_request_id') as $suspensionId) {
            foreach ($this->origins->of($suspensionId) as $report) {
                $ids[] = $report->id;
            }
        }

        return $ids;
    }
}
