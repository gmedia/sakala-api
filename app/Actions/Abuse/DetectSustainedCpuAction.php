<?php

declare(strict_types=1);

namespace App\Actions\Abuse;

use App\Data\Abuse\DetectorFindingData;
use App\Data\Deployment\DeploymentSettingsData;
use App\Enums\AbuseDetectorRule;
use App\Enums\AbuseReportSeverity;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\ProjectMetricMinute;
use App\Models\ProjectProcess;
use App\Services\Abuse\DetectorReports;
use App\Services\Abuse\DetectorRules;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Finds containers that spend an hour at their CPU limit, as a miner would
 * (`abuse:detect-cpu`, every 10 minutes). It only reports: the limit already
 * bounds the harm. Reads the metric minutes of web and worker containers;
 * builds, release commands, and scheduled jobs are not in them.
 */
final class DetectSustainedCpuAction
{
    /** `cpu_percent` is a percent of one core, and 1000 millicores are one core. */
    private const MILLIS_PER_PERCENT = 10;

    public function __construct(
        private readonly DetectorReports $reports,
    ) {}

    /** @return int Projects found, reported or not. */
    public function handle(): int
    {
        if (! DetectorRules::cpuEnabled()) {
            return 0;
        }

        // Whole minutes only.
        $until = CarbonImmutable::now()->startOfMinute();
        $busiest = [];

        foreach ($this->candidates($until) as $candidate) {
            $minutes = $this->busyMinutes($candidate, $until);

            if (count($minutes) >= DetectorRules::cpuMinutes() && count($minutes) > count($busiest[$candidate->project_id]['minutes'] ?? [])) {
                $busiest[$candidate->project_id] = ['container' => $candidate, 'minutes' => $minutes];
            }
        }

        foreach ($busiest as $projectId => ['container' => $container, 'minutes' => $minutes]) {
            try {
                $this->reports->record($projectId, $this->finding($projectId, $container, $minutes, $until));
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return count($busiest);
    }

    /**
     * Containers with enough minutes in the window to be found at all.
     *
     * @return list<ProjectMetricMinute>
     */
    private function candidates(CarbonImmutable $until): array
    {
        return array_values(ProjectMetricMinute::query()
            ->select(['project_id', 'deployment_id', 'process', 'replica'])
            ->where('bucket', '>=', $until->subMinutes(DetectorRules::CPU_WINDOW_MINUTES))
            ->where('bucket', '<', $until)
            ->groupBy(['project_id', 'deployment_id', 'process', 'replica'])
            ->havingRaw('count(*) >= ?', [DetectorRules::cpuMinutes()])
            // A cheap first cut: a container at its limit is not idle, whatever the limit.
            ->havingRaw('sum(cpu_percent_sum) > 0')
            ->orderBy('deployment_id')
            ->orderBy('process')
            ->orderBy('replica')
            ->get()
            ->all());
    }

    /** @return list<array{ended_at: string, cpu_percent_of_limit: int}> Oldest first. */
    private function busyMinutes(ProjectMetricMinute $container, CarbonImmutable $until): array
    {
        $limitMillis = $this->limitMillis($container);

        if ($limitMillis === null) {
            return [];
        }

        $busy = [];

        $minutes = ProjectMetricMinute::query()
            ->where('deployment_id', $container->deployment_id)
            ->where('process', $container->process)
            ->where('replica', $container->replica)
            ->where('bucket', '>=', $until->subMinutes(DetectorRules::CPU_WINDOW_MINUTES))
            ->where('bucket', '<', $until)
            ->orderBy('bucket')
            ->get(['bucket', 'sample_count', 'cpu_percent_sum']);

        foreach ($minutes as $minute) {
            $percent = $minute->cpu_percent_sum / max(1, $minute->sample_count) / ($limitMillis / self::MILLIS_PER_PERCENT) * 100;

            if ($percent >= DetectorRules::cpuPercent()) {
                $busy[] = [
                    'ended_at' => $minute->bucket->toImmutable()->addMinute()->toIso8601ZuluString(),
                    'cpu_percent_of_limit' => (int) round($percent),
                ];
            }
        }

        return $busy;
    }

    /** What the container was started with; null for a deployment that recorded no limit. */
    private function limitMillis(ProjectMetricMinute $container): ?int
    {
        $deployment = Deployment::query()->find($container->deployment_id, ['id', 'effective_resources', 'container_port']);

        if ($deployment === null) {
            return null;
        }

        $millis = $container->process === ProjectProcess::WEB_PROCESS
            ? null
            : (DeploymentSettingsData::recordedWorkerCpuMillis($deployment->id)[$container->process] ?? null);
        $millis ??= data_get($deployment->effective_resources, 'resources.cpu_millis');

        return is_int($millis) && $millis > 0 ? $millis : null;
    }

    /** @param  non-empty-list<array{ended_at: string, cpu_percent_of_limit: int}>  $minutes */
    private function finding(string $projectId, ProjectMetricMinute $container, array $minutes, CarbonImmutable $until): DetectorFindingData
    {
        $since = $until->subMinutes(DetectorRules::CPU_WINDOW_MINUTES);
        $lastRequestAt = Project::query()->find($projectId, ['id', 'last_request_at'])?->last_request_at;
        $hasVisitors = $lastRequestAt !== null && $lastRequestAt->greaterThanOrEqualTo($since);

        return new DetectorFindingData(
            rule: AbuseDetectorRule::CpuSustained,
            severity: $hasVisitors ? AbuseReportSeverity::Low : AbuseReportSeverity::Medium,
            startedAt: CarbonImmutable::parse($minutes[0]['ended_at'])->subMinute(),
            endedAt: CarbonImmutable::parse($minutes[array_key_last($minutes)]['ended_at']),
            restsOnFrom: CarbonImmutable::parse($minutes[max(0, count($minutes) - DetectorRules::cpuMinutes())]['ended_at'] ?? $minutes[0]['ended_at'])->subMinute(),
            thresholds: ['cpu_percent_of_limit' => DetectorRules::cpuPercent(), 'minutes' => DetectorRules::cpuMinutes()],
            minutes: $minutes,
            context: [
                'container' => [
                    'deployment_id' => $container->deployment_id,
                    'process' => $container->process,
                    'replica' => $container->replica,
                    'cpu_limit_millis' => $this->limitMillis($container),
                ],
                'had_requests' => $hasVisitors,
            ],
        );
    }
}
