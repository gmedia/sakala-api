<?php

declare(strict_types=1);

namespace App\Actions\Abuse;

use App\Models\AbuseReport;
use App\Services\Abuse\AbuseReportRules;

/** Deletes reports closed longer ago than the retention, with their timelines. An open report is never deleted. */
final class PruneAbuseReportsAction
{
    private const CHUNK = 500;

    public function handle(): int
    {
        $before = now()->subMonthsNoOverflow(AbuseReportRules::RETENTION_MONTHS);
        $deleted = 0;

        do {
            $ids = AbuseReport::query()->where('resolved_at', '<', $before)->orderBy('id')->limit(self::CHUNK)->pluck('id');
            $deleted += AbuseReport::query()->whereKey($ids)->delete();
        } while ($ids->count() === self::CHUNK);

        return $deleted;
    }
}
