<?php

declare(strict_types=1);

namespace App\Actions\Abuse;

use App\Models\WorkloadEgressMinute;
use App\Services\Abuse\DetectorRules;

/** Deletes outbound connection counts past their retention, whether or not the detector is on. */
final class PruneEgressMinutesAction
{
    private const CHUNK = 5000;

    public function handle(): int
    {
        $before = now()->subDays(DetectorRules::EGRESS_RETENTION_DAYS);
        $deleted = 0;

        do {
            $ids = WorkloadEgressMinute::query()->where('ended_at', '<', $before)->orderBy('ended_at')->limit(self::CHUNK)->pluck('id');
            $deleted += WorkloadEgressMinute::query()->whereKey($ids)->delete();
        } while ($ids->count() === self::CHUNK);

        return $deleted;
    }
}
