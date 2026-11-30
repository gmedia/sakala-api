<?php

declare(strict_types=1);

namespace App\Data\Runtime;

use App\Enums\LimitProfileSource;
use App\Models\LimitProfile;
use App\Models\Project;

/**
 * The limits a workspace runs under: its limit profile, or the default for its
 * type when it has none.
 */
final readonly class WorkspaceLimitsData
{
    public function __construct(
        public int $max_projects,
        public int $max_active_containers,
        public int $max_active_deployments,
        public int $max_memory_mb,
        public int $max_cpu_millis,
        /** Effective deployments per rolling hour; null = no limit. */
        public ?int $max_builds_per_hour,
        public ?LimitProfile $profile = null,
        /** Effective minutes without a request before a project sleeps; 0 = never. */
        public int $idle_sleep_minutes = 0,
        /** Effective most replicas per project. */
        public int $max_replicas = Project::DEFAULT_REPLICAS,
        /** Effective managed databases the workspace may hold; 0 = none. */
        public int $max_databases = 0,
        /** Effective total managed database storage in MB; 0 = none. */
        public int $max_database_storage_mb = 0,
        /** Effective managed buckets the workspace may hold; 0 = none. */
        public int $max_buckets = 0,
        /** Effective MB the workspace's bucket quotas may reserve together; 0 = no new allocation. */
        public int $max_bucket_storage_mb = 0,
        /** Effective worker containers the workspace may run at once; 0 = none (ADR-022). */
        public int $max_worker_containers = 0,
        /** Effective enabled schedules the workspace may hold; 0 = none. */
        public int $max_schedules = 0,
        /** Effective shortest gap between two slots of a schedule, in minutes. */
        public int $min_schedule_interval_minutes = 1,
        /** Effective scheduled runs the workspace runs at once; 0 = none. */
        public int $max_concurrent_job_runs = 0,
        /** Effective managed Valkey stores the workspace may hold; 0 = none (ADR-023). */
        public int $max_valkeys = 0,
        /** Effective MB of `maxmemory` the workspace's stores may reserve together; 0 = no new allocation. */
        public int $max_valkey_memory_mb = 0,
        /** Effective custom domains the workspace may hold; 0 = none (ADR-024). */
        public int $max_custom_domains = 0,
        /** Who attached `profile` (ADR-025); null without a profile. */
        public ?LimitProfileSource $profile_source = null,
    ) {}

    /**
     * The limits under a profile. The five base fields of a profile may be
     * null (ADR-025); they then follow `$defaults`, the limits of the
     * workspace's type without a profile.
     */
    public static function fromProfile(LimitProfile $profile, self $defaults, int $idleSleepMinutes, int $maxReplicas, ?int $maxBuildsPerHour, int $maxDatabases, int $maxDatabaseStorageMb, int $maxBuckets, int $maxBucketStorageMb, ScheduleLimitsData $workloads, int $maxValkeys = 0, int $maxValkeyMemoryMb = 0, int $maxCustomDomains = 0, ?LimitProfileSource $source = null): self
    {
        return new self(
            max_projects: $profile->max_projects ?? $defaults->max_projects,
            max_active_containers: $profile->max_active_containers ?? $defaults->max_active_containers,
            max_active_deployments: $profile->max_active_deployments ?? $defaults->max_active_deployments,
            max_memory_mb: $profile->max_memory_mb ?? $defaults->max_memory_mb,
            max_cpu_millis: $profile->max_cpu_millis ?? $defaults->max_cpu_millis,
            max_builds_per_hour: $maxBuildsPerHour,
            profile: $profile,
            idle_sleep_minutes: $idleSleepMinutes,
            max_replicas: $maxReplicas,
            max_databases: $maxDatabases,
            max_database_storage_mb: $maxDatabaseStorageMb,
            max_buckets: $maxBuckets,
            max_bucket_storage_mb: $maxBucketStorageMb,
            max_worker_containers: $workloads->maxWorkerContainers,
            max_schedules: $workloads->maxSchedules,
            min_schedule_interval_minutes: $workloads->minScheduleIntervalMinutes,
            max_concurrent_job_runs: $workloads->maxConcurrentJobRuns,
            max_valkeys: $maxValkeys,
            max_valkey_memory_mb: $maxValkeyMemoryMb,
            max_custom_domains: $maxCustomDomains,
            profile_source: $source,
        );
    }
}
