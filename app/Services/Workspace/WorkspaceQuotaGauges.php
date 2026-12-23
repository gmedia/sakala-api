<?php

declare(strict_types=1);

namespace App\Services\Workspace;

use App\Data\Workspace\QuotaGaugeData;
use App\Enums\BucketStatus;
use App\Enums\ValkeyMode;
use App\Enums\ValkeyStatus;
use App\Enums\WorkspaceQuota;
use App\Models\ManagedBucket;
use App\Models\ManagedValkey;
use App\Models\Workspace;
use App\Services\Runtime\PilotRuntimeLimitService;
use App\Support\Database\DatabaseSize;

/**
 * Current use of the limits of a workspace that count or measure something it
 * holds; not of how many scheduled runs go at once. The figures are the ones
 * PilotRuntimeLimitService enforces and `GET app/pilot-limits` shows; nothing
 * is counted here a second way.
 */
final class WorkspaceQuotaGauges
{
    public function __construct(private readonly PilotRuntimeLimitService $limits) {}

    /** @return list<QuotaGaugeData> The workspace's own first, then one per bucket and Valkey store. */
    public function for(Workspace $workspace): array
    {
        $quotas = $this->limits->getPilotQuotaLimits($workspace);
        $limits = $quotas->limits;

        return [
            new QuotaGaugeData(WorkspaceQuota::Projects, $quotas->current_projects_count, $limits->max_projects),
            new QuotaGaugeData(WorkspaceQuota::ActiveContainers, $quotas->current_active_containers_count, $limits->max_active_containers),
            new QuotaGaugeData(WorkspaceQuota::WorkerContainers, $quotas->current_worker_containers_count, $limits->max_worker_containers),
            new QuotaGaugeData(WorkspaceQuota::Schedules, $quotas->current_schedules_count, $limits->max_schedules),
            new QuotaGaugeData(WorkspaceQuota::CustomDomains, $quotas->current_custom_domains_count, $limits->max_custom_domains),
            new QuotaGaugeData(WorkspaceQuota::ActiveDeployments, $quotas->current_active_deployments_count, $limits->max_active_deployments),
            new QuotaGaugeData(WorkspaceQuota::BuildsPerHour, $this->limits->recentBuildsIn($workspace), $limits->max_builds_per_hour),
            new QuotaGaugeData(WorkspaceQuota::Databases, $quotas->current_databases_count, $limits->max_databases),
            new QuotaGaugeData(WorkspaceQuota::DatabaseStorage, $quotas->current_database_storage_bytes, DatabaseSize::bytesOf($limits->max_database_storage_mb)),
            new QuotaGaugeData(WorkspaceQuota::Buckets, $quotas->current_buckets_count, $limits->max_buckets),
            new QuotaGaugeData(WorkspaceQuota::BucketAllocation, DatabaseSize::bytesOf($quotas->current_bucket_storage_mb), DatabaseSize::bytesOf($limits->max_bucket_storage_mb)),
            new QuotaGaugeData(WorkspaceQuota::Valkeys, $quotas->current_valkeys_count, $limits->max_valkeys),
            new QuotaGaugeData(WorkspaceQuota::ValkeyAllocation, DatabaseSize::bytesOf($quotas->current_valkey_memory_mb), DatabaseSize::bytesOf($limits->max_valkey_memory_mb)),
            ...$this->buckets($workspace),
            ...$this->valkeys($workspace),
        ];
    }

    /** @return list<QuotaGaugeData> */
    private function buckets(Workspace $workspace): array
    {
        return array_values($workspace->buckets()
            ->whereIn('status', BucketStatus::provisionedCases())
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'size_bytes', 'quota_mb'])
            ->map(static fn (ManagedBucket $bucket): QuotaGaugeData => new QuotaGaugeData(
                WorkspaceQuota::BucketUsage,
                $bucket->size_bytes,
                DatabaseSize::bytesOf($bucket->quota_mb),
                $bucket->id,
                $bucket->name,
            ))->all());
    }

    /** @return list<QuotaGaugeData> */
    private function valkeys(Workspace $workspace): array
    {
        return array_values($workspace->valkeys()
            ->whereIn('status', ValkeyStatus::provisionedCases())
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'mode', 'used_memory_bytes', 'maxmemory_mb'])
            ->map(static fn (ManagedValkey $valkey): QuotaGaugeData => new QuotaGaugeData(
                WorkspaceQuota::ValkeyUsage,
                $valkey->used_memory_bytes,
                DatabaseSize::bytesOf($valkey->maxmemory_mb),
                $valkey->id,
                $valkey->name,
                fillsByDesign: $valkey->mode === ValkeyMode::Cache,
            ))->all());
    }
}
