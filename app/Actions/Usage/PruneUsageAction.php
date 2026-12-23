<?php

declare(strict_types=1);

namespace App\Actions\Usage;

use App\Models\AgentNodeCapacityHour;
use App\Models\AgentNodeStorageSample;
use App\Models\MeteredDay;
use App\Models\ProjectUsageDay;
use App\Models\UsageReconciliation;
use App\Models\WorkspaceStorageSample;
use App\Models\WorkspaceUsageDay;
use App\Services\Usage\UsagePolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Deletes usage older than the retention: daily rows, the samples behind them, and node data. */
final class PruneUsageAction
{
    /** Rows per delete, to keep statements small. */
    public const BATCH_SIZE = 1000;

    public function __construct(private readonly UsagePolicy $policy) {}

    /** @return int Deleted rows. */
    public function handle(): int
    {
        $oldest = $this->policy->oldestKeptDay(CarbonImmutable::now());
        $deleted = 0;

        foreach ([new ProjectUsageDay, new WorkspaceUsageDay, new UsageReconciliation, new MeteredDay] as $model) {
            $deleted += $this->prune(DB::table($model->getTable())->where('day', '<', $oldest->date));
        }

        foreach ([new WorkspaceStorageSample, new AgentNodeStorageSample, new AgentNodeCapacityHour] as $model) {
            $deleted += $this->prune(DB::table($model->getTable())->where('hour', '<', $oldest->start));
        }

        return $deleted + $this->prune(DB::table('usage_storage_snapshots')->where('hour', '<', $oldest->start));
    }

    private function prune(Builder $query): int
    {
        $total = 0;

        do {
            $deleted = $query->clone()->limit(self::BATCH_SIZE)->delete();
            $total += $deleted;
        } while ($deleted >= self::BATCH_SIZE);

        return $total;
    }
}
