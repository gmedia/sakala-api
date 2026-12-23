<?php

declare(strict_types=1);

use App\Enums\DeploymentBuildMode;
use App\Enums\DeploymentStatus;
use App\Enums\QuotaLevel;
use App\Enums\WorkspaceQuota;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** @return array<string, array<string, mixed>> The workspace's own quotas by name, and those of a resource by quota and name. */
function quotaGauges(object $test, User $user, Workspace $workspace): array
{
    return collect($test->actingAs($user, 'web')->getJson("/api/v1/app/workspaces/{$workspace->id}/quotas")->assertOk()->json('data.quotas'))
        ->keyBy(fn (array $gauge): string => $gauge['quota'].($gauge['resource'] === null ? '' : ':'.$gauge['resource']['name']))
        ->all();
}

test('the figures are those of the limits page', function (): void {
    ['workspace' => $workspace, 'owner' => $owner] = bucketTeam(['max_projects' => 5, 'max_builds_per_hour' => 10]);
    $projects = Project::factory()->count(4)->inWorkspace($workspace, $owner)->create();
    Deployment::factory()->for($projects[0])->create(['status' => DeploymentStatus::Failed, 'build_mode' => DeploymentBuildMode::Built, 'sequence' => 1]);
    bucketIn($workspace, storageNode(), ['name' => 'foto', 'quota_mb' => 100, 'reserved_quota_mb' => 100, 'size_bytes' => 100 * 1024 * 1024]);

    $gauges = quotaGauges($this, $owner, $workspace);
    $limits = $this->getJson("/api/v1/app/pilot-limits?workspace_id={$workspace->id}")->assertOk()->json('data.quotas');

    expect($gauges['projects'])->toBe(['quota' => 'projects', 'unit' => 'count', 'used' => 4, 'limit' => 5, 'level' => 'warning', 'resource' => null]);

    foreach ([
        'projects' => ['current_projects_count', 'max_projects_per_user', 1],
        'active_containers' => ['current_active_containers_count', 'max_active_containers', 1],
        'worker_containers' => ['current_worker_containers_count', 'max_worker_containers', 1],
        'schedules' => ['current_schedules_count', 'max_schedules', 1],
        'custom_domains' => ['current_custom_domains_count', 'max_custom_domains', 1],
        'active_deployments' => ['current_active_deployments_count', 'max_active_deployments_per_user', 1],
        'databases' => ['current_databases_count', 'max_databases', 1],
        'buckets' => ['current_buckets_count', 'max_buckets', 1],
        'bucket_allocation' => ['current_bucket_storage_mb', 'max_bucket_storage_mb', 1024 * 1024],
        'valkeys' => ['current_valkeys_count', 'max_valkeys', 1],
        'valkey_allocation' => ['current_valkey_memory_mb', 'max_valkey_memory_mb', 1024 * 1024],
    ] as $quota => [$current, $max, $unit]) {
        expect($gauges[$quota]['used'])->toBe($limits[$current] * $unit)
            ->and($gauges[$quota]['limit'])->toBe($limits[$max] * $unit);
    }

    expect($gauges['database_storage']['limit'])->toBe($limits['max_database_storage_mb'] * 1024 * 1024)
        ->and($gauges['builds_per_hour'])->toMatchArray(['used' => 1, 'limit' => 10, 'level' => null])
        ->and($gauges['bucket_usage:foto'])->toMatchArray(['unit' => 'bytes', 'level' => 'reached'])
        // Every quota of the workspace itself is always listed.
        ->and(collect($gauges)->whereNull('resource'))->toHaveCount(count(WorkspaceQuota::cases()) - 2);
});

test('an unmeasured bucket is unknown and an unlimited quota has no level', function (): void {
    ['workspace' => $workspace, 'owner' => $owner] = bucketTeam(['max_builds_per_hour' => 0]);
    bucketIn($workspace, storageNode(), ['name' => 'baru', 'size_bytes' => null]);

    $gauges = quotaGauges($this, $owner, $workspace);

    expect($gauges['bucket_usage:baru'])->toMatchArray(['used' => null, 'level' => null])
        ->and($gauges['builds_per_hour'])->toMatchArray(['limit' => null, 'level' => null]);
});

test('members read the quotas, outsiders do not, and admins use the admin route', function (): void {
    ['workspace' => $workspace, 'viewer' => $viewer, 'outsider' => $outsider, 'admin' => $admin] = bucketTeam();
    $url = "/api/v1/app/workspaces/{$workspace->id}/quotas";
    $adminUrl = "/api/v1/admin/workspaces/{$workspace->id}/quotas";

    $this->actingAs($viewer, 'web')->getJson($url)->assertOk()->assertJsonPath('data.workspace_id', $workspace->id)->assertJsonPath('data.warning_percent', 80);
    $this->getJson($adminUrl)->assertForbidden();
    $this->actingAs($outsider, 'web')->getJson($url)->assertForbidden();
    $this->actingAs($admin, 'web')->getJson($url)->assertForbidden();
    $this->getJson($adminUrl)->assertOk()->assertJsonPath('data.workspace_id', $workspace->id);
});

test('the level follows the share of the limit', function (int $used, ?int $limit, ?QuotaLevel $level): void {
    expect(QuotaLevel::of($used, $limit))->toBe($level);
})->with([
    'below 80 %' => [79, 100, null],
    'at 80 %' => [80, 100, QuotaLevel::Warning],
    'one below the limit' => [99, 100, QuotaLevel::Warning],
    'at the limit' => [100, 100, QuotaLevel::Reached],
    'over the limit' => [3, 2, QuotaLevel::Reached],
    'nothing allowed, something held' => [1, 0, QuotaLevel::Reached],
    'nothing allowed or held' => [0, 0, null],
    'no limit' => [1000, null, null],
    'two of three' => [2, 3, null],
]);
