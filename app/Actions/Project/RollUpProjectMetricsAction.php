<?php

declare(strict_types=1);

namespace App\Actions\Project;

use App\Actions\Agent\RecordWorkloadMetricsAction;
use App\Models\ProjectMetricHour;
use App\Models\ProjectMetricMinute;
use App\Support\Metrics\RestartCounter;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Fold minute rows into hourly rows, then prune both past their retention.
 *
 * Every run recomputes the previous and the current hour from scratch and
 * replaces their hourly rows, so it is idempotent, a late sample (younger
 * than RecordWorkloadMetricsAction::MAX_SAMPLE_AGE_SECONDS) still reaches its
 * hour, and the current hour fills in as it goes. After the scheduler was
 * down, it starts from the latest hourly row instead, as far back as minute
 * rows are kept whole.
 */
final class RollUpProjectMetricsAction
{
    /** Rows per upsert and per prune delete, to keep statements small. */
    public const BATCH_SIZE = 500;

    /**
     * @return array{hours: int, pruned_minutes: int, pruned_hours: int}
     */
    public function handle(int $minuteRetentionHours, int $hourlyRetentionDays): array
    {
        $now = CarbonImmutable::now();
        $oldestWhole = $this->oldestWholeHour($now, $minuteRetentionHours);
        $start = $this->windowStart($now, $oldestWhole);
        $hours = $this->rollUp($start, $now->startOfHour()->addHour());
        $this->fillActiveMinutes($oldestWhole, $start);

        return [
            'hours' => $hours,
            'pruned_minutes' => $this->prune(new ProjectMetricMinute, $now->subHours($minuteRetentionHours)),
            'pruned_hours' => $this->prune(new ProjectMetricHour, $now->subDays($hourlyRetentionDays)),
        ];
    }

    /**
     * The oldest hour whose minute rows are all still kept: recomputing a
     * partly pruned hour would overwrite a complete hourly row.
     */
    private function oldestWholeHour(CarbonImmutable $now, int $minuteRetentionHours): CarbonImmutable
    {
        $retained = $now->subHours($minuteRetentionHours);

        return $retained->equalTo($retained->startOfHour()) ? $retained : $retained->startOfHour()->addHour();
    }

    private function windowStart(CarbonImmutable $now, CarbonImmutable $oldestWhole): CarbonImmutable
    {
        $previousHour = $now->startOfHour()->subHour();
        $latest = ProjectMetricHour::query()->max('bucket');

        if ($latest === null) {
            $start = $oldestWhole;
        } else {
            $latestHour = CarbonImmutable::parse($latest)->utc();
            $start = $latestHour->lessThan($previousHour) ? $latestHour : $previousHour;
        }

        return $start->max($oldestWhole);
    }

    /**
     * The minute rows from an hour before `$start` give each replica's
     * restart counter a starting reading; only hours from `$start` are
     * written.
     */
    private function rollUp(CarbonImmutable $start, CarbonImmutable $end): int
    {
        $minutes = ProjectMetricMinute::query()
            ->where('bucket', '>=', $start->subHour())
            ->where('bucket', '<', $end)
            ->orderBy('deployment_id')
            ->orderBy('process')
            ->orderBy('replica')
            ->orderBy('bucket')
            ->cursor();

        $model = new ProjectMetricHour;
        $hours = [];
        $series = null;
        $previousRestarts = null;
        $written = 0;

        foreach ($minutes as $minute) {
            $minuteSeries = $minute->deployment_id.'|'.$minute->process.'|'.$minute->replica;

            if ($minuteSeries !== $series) {
                $series = $minuteSeries;
                $previousRestarts = null;
            }

            $restarts = RestartCounter::increase($previousRestarts, $minute->restart_count);
            $previousRestarts = $minute->restart_count;
            $hour = CarbonImmutable::instance($minute->bucket)->utc()->startOfHour();

            if ($hour->lessThan($start)) {
                continue;
            }

            $key = $minuteSeries.'|'.$hour->getTimestamp();
            $row = $hours[$key] ?? null;

            $hours[$key] = $row === null ? [
                'project_id' => $minute->project_id,
                'deployment_id' => $minute->deployment_id,
                'process' => $minute->process,
                'replica' => $minute->replica,
                'bucket' => $model->fromDateTime($hour),
                'sample_count' => $minute->sample_count,
                'cpu_percent_sum' => $minute->cpu_percent_sum,
                'cpu_percent_max' => $minute->cpu_percent_max,
                'memory_bytes_sum' => $minute->memory_bytes_sum,
                'memory_bytes_max' => $minute->memory_bytes_max,
                'memory_limit_bytes' => $minute->memory_limit_bytes,
                'restart_count' => $minute->restart_count,
                'restarts' => $restarts,
                // Every minute row holds at least one sample.
                'active_minutes' => 1,
                'last_sampled_at' => $model->fromDateTime($minute->last_sampled_at),
            ] : [
                ...$row,
                'sample_count' => $row['sample_count'] + $minute->sample_count,
                'cpu_percent_sum' => $row['cpu_percent_sum'] + $minute->cpu_percent_sum,
                'cpu_percent_max' => max($row['cpu_percent_max'], $minute->cpu_percent_max),
                'memory_bytes_sum' => $row['memory_bytes_sum'] + $minute->memory_bytes_sum,
                'memory_bytes_max' => max($row['memory_bytes_max'], $minute->memory_bytes_max),
                // Rows come oldest first, so the latest minute wins.
                'memory_limit_bytes' => $minute->memory_limit_bytes,
                'restart_count' => $minute->restart_count,
                'restarts' => $row['restarts'] + $restarts,
                'active_minutes' => $row['active_minutes'] + 1,
                'last_sampled_at' => $model->fromDateTime($minute->last_sampled_at),
            ];

            // Rows come by process and replica, then by time, so every row but the one
            // being filled is final.
            if (count($hours) > self::BATCH_SIZE) {
                $written += $this->flush($hours, keep: $key);
            }
        }

        return $written + $this->flush($hours);
    }

    /**
     * Count the active minutes of hours before `$end` that the release without
     * `active_minutes` rolled up: before this one was deployed, or while it
     * was rolled back. Its upsert leaves the column alone, so rows it created
     * hold null, and rows it only updated hold a count that stopped early;
     * those are at most in the two hours before its first null row, the hours
     * every run recomputes. Nothing else of the row changes, and a row whose
     * minutes are not all there any more (the sample counts differ) is left.
     */
    private function fillActiveMinutes(CarbonImmutable $oldestWhole, CarbonImmutable $end): void
    {
        $oldestUnknown = ProjectMetricHour::query()
            ->whereNull('active_minutes')
            ->where('bucket', '>=', $oldestWhole)
            ->where('bucket', '<', $end)
            ->min('bucket');

        if ($oldestUnknown === null) {
            return;
        }

        $hour = CarbonImmutable::parse($oldestUnknown)->utc()->subHours(2)->max($oldestWhole);

        for (; $hour->lessThan($end); $hour = $hour->addHour()) {
            $minutes = ProjectMetricMinute::query()
                ->whereColumn('project_metric_minutes.deployment_id', 'project_metric_hours.deployment_id')
                ->whereColumn('project_metric_minutes.process', 'project_metric_hours.process')
                ->whereColumn('project_metric_minutes.replica', 'project_metric_hours.replica')
                ->where('project_metric_minutes.bucket', '>=', $hour)
                ->where('project_metric_minutes.bucket', '<', $hour->addHour());

            ProjectMetricHour::query()
                ->where('bucket', $hour)
                ->where('sample_count', $minutes->clone()->selectRaw('sum(sample_count)'))
                ->update(['active_minutes' => $minutes->clone()->selectRaw('count(*)')]);
        }
    }

    /**
     * Write every finished hourly row, replacing what was stored. With `keep`,
     * the row still being filled stays in memory.
     *
     * @param  array<string, array<string, mixed>>  $hours
     */
    private function flush(array &$hours, ?string $keep = null): int
    {
        $kept = $keep !== null ? [$keep => $hours[$keep]] : [];
        $rows = array_values(array_diff_key($hours, $kept));
        $hours = $kept;

        foreach (array_chunk($rows, self::BATCH_SIZE) as $chunk) {
            ProjectMetricHour::query()->upsert($chunk, ProjectMetricHour::UNIQUE_BY);
        }

        return count($rows);
    }

    private function prune(Model $model, CarbonImmutable $cutoff): int
    {
        $pruned = 0;

        do {
            $deleted = DB::table($model->getTable())
                ->where('bucket', '<', $model->fromDateTime($cutoff))
                ->limit(self::BATCH_SIZE)
                ->delete();

            $pruned += $deleted;
        } while ($deleted >= self::BATCH_SIZE);

        return $pruned;
    }
}
