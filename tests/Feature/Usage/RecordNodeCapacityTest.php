<?php

declare(strict_types=1);

use App\Actions\Project\RollUpProjectMetricsAction;
use App\Data\Agent\BucketSizesData;
use App\Data\Agent\DatabaseSizesData;
use App\Data\Agent\WorkloadMetricsData;
use App\Models\AgentNodeCapacityHour;
use App\Models\ProjectMetricHour;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.usage_metering.enabled' => true, 'sakala.agent.offline_after_seconds' => 60]);
    $this->travelTo(CarbonImmutable::parse('2026-12-22 10:00:00', 'UTC'));
    $this->node = idleSleepNode(['last_seen_at' => null, 'metadata' => null]);
});

/** One web sample taken now. */
function usageSample(string $projectId, string $deploymentId, ?CarbonImmutable $at = null): WorkloadMetricsData
{
    return WorkloadMetricsData::fromReport([[
        'project_id' => $projectId,
        'deployment_id' => $deploymentId,
        'replica' => 0,
        'sampled_at' => ($at ?? CarbonImmutable::now())->toIso8601String(),
        'cpu_percent' => 1.0,
        'memory_bytes' => 1000,
        'memory_limit_bytes' => null,
        'restart_count' => 0,
    ]]);
}

test('nothing is recorded while metering is off', function (): void {
    config(['sakala.usage_metering.enabled' => false]);

    usageHeartbeat($this->node);
    $this->travel(10)->seconds();
    usageHeartbeat($this->node);

    expect(AgentNodeCapacityHour::query()->count())->toBe(0)
        ->and($this->node->fresh()->last_seen_at->equalTo(now()->startOfSecond()))->toBeTrue();
});

test('the previous container count holds until the next heartbeat', function (): void {
    usageHeartbeat($this->node, active: 2);
    $this->travel(10)->seconds();
    usageHeartbeat($this->node, active: 5);
    $this->travel(20)->seconds();
    usageHeartbeat($this->node, active: 0);

    expect(AgentNodeCapacityHour::query()->sole())
        ->heartbeat_count->toBe(3)
        ->covered_seconds->toBe(30)
        ->active_workload_seconds->toBe(2 * 10 + 5 * 20);
});

test('a gap longer than the offline limit and an unknown count are not covered', function (): void {
    usageHeartbeat($this->node, active: 2);
    $this->travel(61)->seconds();
    usageHeartbeat($this->node, active: null);
    $this->travel(10)->seconds();
    usageHeartbeat($this->node, active: 2);

    expect(AgentNodeCapacityHour::query()->sole())->heartbeat_count->toBe(3)->covered_seconds->toBe(0);
});

test('time between two heartbeats is split at the hour', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-22 10:59:50', 'UTC'));
    usageHeartbeat($this->node, active: 3);
    $this->travel(30)->seconds();
    usageHeartbeat($this->node, active: 3);

    expect(AgentNodeCapacityHour::query()->orderBy('hour')->get()->map->only(['covered_seconds', 'active_workload_seconds', 'heartbeat_count'])->all())->toBe([
        ['covered_seconds' => 10, 'active_workload_seconds' => 30, 'heartbeat_count' => 1],
        ['covered_seconds' => 20, 'active_workload_seconds' => 60, 'heartbeat_count' => 1],
    ]);
});

test('each minute with a sample counts once, an empty sample included, a missing list and a stale one not', function (): void {
    [$project, $deployment] = idleSleepProject($this->node);

    usageHeartbeat($this->node, metrics: usageSample($project->id, $deployment->id));
    $this->travel(20)->seconds();
    usageHeartbeat($this->node, metrics: usageSample($project->id, $deployment->id));
    usageHeartbeat($this->node);
    $this->travel(60)->seconds();
    usageHeartbeat($this->node, metrics: WorkloadMetricsData::fromReport([]));
    $this->travel(60)->seconds();
    usageHeartbeat($this->node, metrics: usageSample($project->id, $deployment->id, CarbonImmutable::now()->subMinutes(11)));

    expect(AgentNodeCapacityHour::query()->sole()->sampled_minutes)->toBe(2);
});

test('a sample taken before the hour counts in the hour its metric row is in', function (): void {
    [$project, $deployment] = idleSleepProject($this->node);
    $this->travelTo(CarbonImmutable::parse('2026-12-22 11:00:05', 'UTC'));

    usageHeartbeat($this->node, metrics: usageSample($project->id, $deployment->id, CarbonImmutable::parse('2026-12-22 10:59:58', 'UTC')));

    expect(AgentNodeCapacityHour::query()->orderBy('hour')->pluck('sampled_minutes')->all())->toBe([1, 0]);
});

test('the latest storage totals stay when a heartbeat carries none', function (): void {
    usageHeartbeat($this->node, databases: new DatabaseSizesData(['p_a' => 100, 'p_b' => 50]), buckets: new BucketSizesData(['s_a' => 7]));
    $this->travel(10)->seconds();
    usageHeartbeat($this->node);

    expect(AgentNodeCapacityHour::query()->sole())->database_bytes->toBe(150)->bucket_bytes->toBe(7);
});

test('the roll-up marks finished hours, and a later heartbeat keeps the mark', function (): void {
    [$project, $deployment] = idleSleepProject($this->node);
    usageHeartbeat($this->node, metrics: usageSample($project->id, $deployment->id));
    app(RollUpProjectMetricsAction::class)->handle(24, 30);
    expect(AgentNodeCapacityHour::query()->sole()->metrics_rolled_up_at)->toBeNull();

    $this->travelTo(CarbonImmutable::parse('2026-12-22 11:00:05', 'UTC'));
    app(RollUpProjectMetricsAction::class)->handle(24, 30);
    usageHeartbeat($this->node, metrics: usageSample($project->id, $deployment->id, CarbonImmutable::parse('2026-12-22 10:59:58', 'UTC')));

    $hour = AgentNodeCapacityHour::query()->orderBy('hour')->first();
    expect($hour->metrics_rolled_up_at)->not->toBeNull()->and($hour->sampled_minutes)->toBe(2);
});

test('hours whose minute rows were lost before a roll-up stay unmarked', function (): void {
    [$project, $deployment] = idleSleepProject($this->node);
    usageHeartbeat($this->node, metrics: usageSample($project->id, $deployment->id));

    // The scheduler was down for longer than minute rows are kept.
    $this->travel(30)->hours();
    app(RollUpProjectMetricsAction::class)->handle(24, 30);

    expect(ProjectMetricHour::query()->count())->toBe(0)
        ->and(AgentNodeCapacityHour::query()->sole()->metrics_rolled_up_at)->toBeNull();
});
