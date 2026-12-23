<?php

declare(strict_types=1);

namespace App\Actions\Abuse;

use App\Enums\AbuseReportSource;
use App\Models\AbuseReport;
use App\Services\Abuse\AbuseReportRules;
use App\Services\Abuse\SuspensionAppeals;

/**
 * Deletes reports and appeals closed longer ago than the retention, with their
 * timelines. An open one is never deleted, nor a report behind a suspension
 * whose appeal is open: the admin who decides needs it.
 */
final class PruneAbuseReportsAction
{
    private const CHUNK = 500;

    public function __construct(
        private readonly SuspensionAppeals $appeals,
    ) {}

    public function handle(): int
    {
        $before = now()->subMonthsNoOverflow(AbuseReportRules::RETENTION_MONTHS);
        $needed = $this->neededByOpenAppeals();
        $deleted = 0;

        do {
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
            foreach ($this->appeals->reportsBehind($suspensionId) as $report) {
                $ids[] = $report->id;
            }
        }

        return $ids;
    }
}
