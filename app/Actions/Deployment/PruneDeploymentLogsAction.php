<?php

declare(strict_types=1);

namespace App\Actions\Deployment;

use App\Data\Deployment\PruneDeploymentLogsResultData;
use App\Enums\DeploymentStatus;
use App\Models\Deployment;
use App\Models\DeploymentEvent;
use App\Models\DeploymentLog;
use App\Models\ProjectRuntimeLogDay;
use App\Services\Deployment\RuntimeLogPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

final class PruneDeploymentLogsAction
{
    /** @var list<DeploymentStatus> */
    public const TERMINAL_STATUSES = [
        DeploymentStatus::Succeeded,
        DeploymentStatus::Failed,
        DeploymentStatus::Cancelled,
    ];

    public function __construct(
        private readonly RuntimeLogPolicy $runtimePolicy,
    ) {}

    /**
     * Prune deployment logs and events belonging to terminal deployments older than the retention threshold.
     *
     * While runtime log search is on, runtime lines follow their own rolling
     * rule instead: each is deleted once it is older than the retention,
     * whatever its deployment's status, and the terminal rule leaves them
     * alone. A live deployment counts as `succeeded` from the moment it was
     * deployed, so under the terminal rule alone its runtime lines would all
     * go at once a week after the deploy. Daily usage rows older than the
     * retention plus one day go too. While it is off, nothing changes.
     */
    public function handle(
        ?int $days = null,
        bool $dryRun = false,
        int $batchSize = 1000,
    ): PruneDeploymentLogsResultData {
        $effectiveDays = $days ?? (int) config('sakala.pilot_limits.log_retention_days', 7);

        if ($effectiveDays < 1) {
            throw new InvalidArgumentException('Retention days must be at least 1.');
        }

        if ($batchSize < 1) {
            throw new InvalidArgumentException('Batch size must be at least 1.');
        }

        $cutoffDate = CarbonImmutable::now()->subDays($effectiveDays);

        $eligibleDeployments = $this->eligibleDeployments($cutoffDate);
        $terminalDeploymentIds = (clone $eligibleDeployments)->select('id');

        $affectedDeploymentsCount = $eligibleDeployments->count();
        $runtimeRolling = RuntimeLogPolicy::enabled();

        if ($dryRun) {
            $candidateLogsCount = $this->terminalLogs($terminalDeploymentIds, $runtimeRolling)->count();

            $candidateEventsCount = DeploymentEvent::query()
                ->whereIn('deployment_id', $terminalDeploymentIds)
                ->count();

            return new PruneDeploymentLogsResultData(
                prunedLogsCount: $candidateLogsCount,
                prunedEventsCount: $candidateEventsCount,
                affectedDeploymentsCount: $affectedDeploymentsCount,
                isDryRun: true,
                retentionDays: $effectiveDays,
                cutoffDate: $cutoffDate,
                runtimeRolling: $runtimeRolling,
                prunedRuntimeLogsCount: $runtimeRolling ? $this->expiredRuntimeLogs($cutoffDate)->count() : 0,
                prunedRuntimeUsageDaysCount: $runtimeRolling ? $this->expiredUsageDays($cutoffDate)->count() : 0,
            );
        }

        $prunedLogsCount = 0;
        do {
            /** @var list<int> $logIds */
            $logIds = $this->terminalLogs($terminalDeploymentIds, $runtimeRolling)
                ->orderBy('id')
                ->limit($batchSize)
                ->pluck('id')
                ->all();

            if ($logIds === []) {
                break;
            }

            $deleted = DeploymentLog::query()
                ->whereIn('id', $logIds)
                ->delete();

            $prunedLogsCount += $deleted;
        } while ($deleted > 0);

        $prunedEventsCount = 0;
        do {
            /** @var list<int> $eventIds */
            $eventIds = DeploymentEvent::query()
                ->whereIn('deployment_id', $terminalDeploymentIds)
                ->orderBy('id')
                ->limit($batchSize)
                ->pluck('id')
                ->all();

            if ($eventIds === []) {
                break;
            }

            $deleted = DeploymentEvent::query()
                ->whereIn('id', $eventIds)
                ->delete();

            $prunedEventsCount += $deleted;
        } while ($deleted > 0);

        $prunedRuntimeLogsCount = 0;
        $prunedRuntimeUsageDaysCount = 0;

        if ($runtimeRolling) {
            do {
                /** @var list<int> $logIds */
                $logIds = $this->expiredRuntimeLogs($cutoffDate)
                    ->orderBy('recorded_at')
                    ->limit($batchSize)
                    ->pluck('id')
                    ->all();

                if ($logIds === []) {
                    break;
                }

                $deleted = DeploymentLog::query()
                    ->whereIn('id', $logIds)
                    ->delete();

                $prunedRuntimeLogsCount += $deleted;
            } while ($deleted > 0);

            $prunedRuntimeUsageDaysCount = $this->expiredUsageDays($cutoffDate)->delete();
        }

        return new PruneDeploymentLogsResultData(
            prunedLogsCount: $prunedLogsCount,
            prunedEventsCount: $prunedEventsCount,
            affectedDeploymentsCount: $affectedDeploymentsCount,
            isDryRun: false,
            retentionDays: $effectiveDays,
            cutoffDate: $cutoffDate,
            runtimeRolling: $runtimeRolling,
            prunedRuntimeLogsCount: $prunedRuntimeLogsCount,
            prunedRuntimeUsageDaysCount: $prunedRuntimeUsageDaysCount,
        );
    }

    /**
     * Lines of terminal deployments past the retention. With the rolling
     * runtime rule on, runtime lines are not among them.
     *
     * @param  Builder<Deployment>  $terminalDeploymentIds
     * @return Builder<DeploymentLog>
     */
    private function terminalLogs(Builder $terminalDeploymentIds, bool $runtimeRolling): Builder
    {
        return DeploymentLog::query()
            ->whereIn('deployment_id', $terminalDeploymentIds)
            ->when($runtimeRolling, fn (Builder $query) => $query->where('runtime', false));
    }

    /**
     * Runtime lines older than the retention (deployment_logs_runtime_recorded_idx).
     *
     * @return Builder<DeploymentLog>
     */
    private function expiredRuntimeLogs(CarbonImmutable $cutoffDate): Builder
    {
        return DeploymentLog::query()
            ->where('runtime', true)
            ->where('recorded_at', '<', $cutoffDate);
    }

    /**
     * Daily usage rows a day older than the oldest runtime line kept.
     *
     * @return Builder<ProjectRuntimeLogDay>
     */
    private function expiredUsageDays(CarbonImmutable $cutoffDate): Builder
    {
        return ProjectRuntimeLogDay::query()
            ->where('day', '<', $this->runtimePolicy->day($cutoffDate->subDays(RuntimeLogPolicy::USAGE_DAYS_KEPT_AFTER_RETENTION)));
    }

    /**
     * @return Builder<Deployment>
     */
    private function eligibleDeployments(CarbonImmutable $cutoffDate): Builder
    {
        return Deployment::query()
            ->whereIn('status', self::TERMINAL_STATUSES)
            ->where(function (Builder $query) use ($cutoffDate): void {
                $query
                    ->where('finished_at', '<', $cutoffDate)
                    ->orWhere(function (Builder $query) use ($cutoffDate): void {
                        $query
                            ->whereNull('finished_at')
                            ->where('cancelled_at', '<', $cutoffDate);
                    })
                    ->orWhere(function (Builder $query) use ($cutoffDate): void {
                        $query
                            ->whereNull('finished_at')
                            ->whereNull('cancelled_at')
                            ->where('created_at', '<', $cutoffDate);
                    });
            });
    }
}
