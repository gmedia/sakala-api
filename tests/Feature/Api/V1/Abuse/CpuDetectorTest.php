<?php

declare(strict_types=1);

use App\Actions\Abuse\CloseAbuseReportAction;
use App\Enums\AbuseReportCategory;
use App\Enums\AbuseReportSeverity;
use App\Enums\AbuseReportSource;
use App\Enums\AgentCommandType;
use App\Enums\ProjectStatus;
use App\Models\AbuseReport;
use App\Models\AgentCommand;
use App\Models\Deployment;
use App\Models\ProjectMetricMinute;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-25T09:00:30Z'));
    enableAbuseReports();
    config(['sakala.abuse_detectors.cpu.enabled' => true]);
    [$this->project, $this->deployment] = idleSleepProject(idleSleepNode(), ['last_request_at' => null]);
    // Half a core, so 50 percent of one core is the whole limit.
    $this->deployment->update(['effective_resources' => ['resources' => ['cpu_millis' => 500]]]);
});

/**
 * One row for each of the last minutes, two samples each.
 *
 * @param  float  $corePercent  Percent of one core, as the node reports it.
 */
function cpuMinutes(Deployment $deployment, int $minutes, float $corePercent, array $overrides = []): void
{
    $until = CarbonImmutable::now()->startOfMinute();

    foreach (range(1, $minutes) as $ago) {
        metricMinuteRow($deployment, $until->subMinutes($ago), ['sample_count' => 2, 'cpu_percent_sum' => $corePercent * 2, 'cpu_percent_max' => $corePercent, ...$overrides]);
    }
}

function detectCpu(int $found): void
{
    test()->artisan('abuse:detect-cpu')->expectsOutput("Found {$found} projects at their CPU limit.")->assertSuccessful();
}

test('an hour at the limit without visitors is one report, never a suspension', function (): void {
    config(['sakala.abuse_detectors.egress.auto_suspend' => true, 'sakala.abuse_detectors.egress.enabled' => true]);
    cpuMinutes($this->deployment, 60, 49.0);

    detectCpu(1);
    detectCpu(1);

    $report = AbuseReport::query()->sole();
    expect($report)
        ->source->toBe(AbuseReportSource::DetectorCpu)
        ->category->toBe(AbuseReportCategory::Mining)
        ->severity->toBe(AbuseReportSeverity::Medium)
        ->occurrences->toBe(2)
        ->and($report->evidence)->toMatchArray([
            'rule' => 'cpu_sustained',
            'thresholds' => ['cpu_percent_of_limit' => 85, 'minutes' => 55],
            'peak' => ['cpu_percent_of_limit' => 98],
            'container' => ['deployment_id' => $this->deployment->id, 'process' => 'web', 'replica' => 0, 'cpu_limit_millis' => 500],
            'had_requests' => false,
        ])
        ->and($report->evidence['minutes'])->toHaveCount(60)
        ->and($report->evidence['minutes'][59])->toEqual(['ended_at' => '2026-12-25T09:00:00Z', 'cpu_percent_of_limit' => 98])
        ->and($this->project->fresh()->status)->toBe(ProjectStatus::Active);
});

test('with visitors it is a weaker sign', function (): void {
    $this->project->forceFill(['last_request_at' => now()->subMinutes(5)])->save();
    cpuMinutes($this->deployment, 60, 49.0);

    detectCpu(1);

    expect(AbuseReport::query()->sole())->severity->toBe(AbuseReportSeverity::Low)->evidence->toMatchArray(['had_requests' => true]);
});

test('ordinary load is not found', function (int $minutes, float $corePercent): void {
    cpuMinutes($this->deployment, $minutes, $corePercent);

    detectCpu(0);

    expect(AbuseReport::query()->exists())->toBeFalse();
})->with([
    'just under the share of the limit' => [60, 42.0],
    'one minute short' => [54, 50.0],
    'a short job' => [20, 50.0],
]);

test('busy minutes with quiet ones in between do not add up', function (): void {
    cpuMinutes($this->deployment, 60, 49.0);
    ProjectMetricMinute::query()->orderBy('bucket')->limit(6)->get()->each->update(['cpu_percent_sum' => 1.0]);

    detectCpu(0);
});

test('a deployment that recorded no limit is not judged', function (): void {
    $this->deployment->update(['effective_resources' => null]);
    cpuMinutes($this->deployment, 60, 100.0);

    detectCpu(0);
});

test('a worker is measured against its own limit', function (?int $workerMillis, int $found): void {
    AgentCommand::factory()->create([
        'type' => AgentCommandType::DeployProject,
        'project_id' => $this->project->id,
        'deployment_id' => $this->deployment->id,
        'payload' => ['processes' => [['name' => 'antrean', 'command' => 'php artisan queue:work', 'replicas' => 1, 'resources' => ['memory_mb' => null, 'cpu_millis' => $workerMillis, 'pids_limit' => null]]]],
    ]);
    cpuMinutes($this->deployment, 60, 24.0, ['process' => 'antrean']);

    detectCpu($found);
})->with([
    'a quarter core, all of it used' => [250, 1],
    'the limit of the deployment, half of it used' => [null, 0],
]);

test('a dismissed worker stays quiet for a week', function (): void {
    cpuMinutes($this->deployment, 60, 50.0);
    detectCpu(1);
    app(CloseAbuseReportAction::class)->dismiss(adminApiAdmin(), AbuseReport::query()->sole(), 'Worker render video.');

    detectCpu(1);
    expect(AbuseReport::query()->count())->toBe(1);

    $this->travel(8)->days();
    cpuMinutes($this->deployment, 60, 50.0);
    detectCpu(1);
    expect(AbuseReport::query()->open()->count())->toBe(1);
});

test('nothing with a flag off', function (string $flag): void {
    config([$flag => false]);
    cpuMinutes($this->deployment, 60, 50.0);

    detectCpu(0);
})->with(['sakala.abuse_detectors.cpu.enabled', 'sakala.abuse_reports.enabled']);
