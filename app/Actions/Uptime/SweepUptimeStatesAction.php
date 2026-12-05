<?php

declare(strict_types=1);

namespace App\Actions\Uptime;

use App\Enums\UptimeStatus;
use App\Models\ProjectUptimeState;
use App\Services\Uptime\UptimePolicy;
use App\Services\Uptime\UptimeTransitions;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * States whose node stopped sending checks become `not_monitored` (shown as
 * `no_recent_checks`), and their open incident ends without an email
 * (uptime:sweep, every minute). A state is stale after
 * UptimePolicy::staleAfterSeconds() without a check; an `up` state stores
 * its check time only every UptimePolicy::STEADY_WRITE_SECONDS, so it gets
 * that much longer. Does nothing while uptime alerts are off.
 */
final class SweepUptimeStatesAction
{
    public function __construct(
        private readonly UptimePolicy $policy,
        private readonly UptimeTransitions $transitions,
    ) {}

    /** @return int States that stopped being monitored. */
    public function handle(): int
    {
        if (! UptimePolicy::enabled()) {
            return 0;
        }

        $now = CarbonImmutable::now();
        $swept = 0;

        foreach ($this->stale(ProjectUptimeState::query(), $now)->orderBy('project_id')->pluck('project_id') as $projectId) {
            $swept += DB::transaction(function () use ($projectId, $now): int {
                // Re-read under the lock: a heartbeat may have just checked it.
                $state = $this->stale(ProjectUptimeState::query()->whereKey($projectId), $now)
                    ->lockForUpdate()
                    ->first();

                if ($state === null) {
                    return 0;
                }

                $this->transitions->stopMonitoring($state, $now);
                $state->save();

                return 1;
            });
        }

        return $swept;
    }

    /**
     * @param  Builder<ProjectUptimeState>  $query
     * @return Builder<ProjectUptimeState>
     */
    private function stale(Builder $query, CarbonImmutable $now): Builder
    {
        $staleBefore = $now->subSeconds($this->policy->staleAfterSeconds());

        return $query
            ->where('status', '!=', UptimeStatus::NotMonitored)
            ->where(function (Builder $query) use ($staleBefore): void {
                $query
                    ->where(fn (Builder $query) => $query
                        ->where('status', UptimeStatus::Up)
                        ->where('last_checked_at', '<', $staleBefore->subSeconds(UptimePolicy::STEADY_WRITE_SECONDS)))
                    ->orWhere(fn (Builder $query) => $query
                        ->where('status', '!=', UptimeStatus::Up)
                        ->where('last_checked_at', '<', $staleBefore));
            });
    }
}
