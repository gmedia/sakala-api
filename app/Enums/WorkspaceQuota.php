<?php

declare(strict_types=1);

namespace App\Enums;

/** What a workspace, or one of its buckets or Valkey stores, has a limit for. */
enum WorkspaceQuota: string
{
    case Projects = 'projects';

    case ActiveContainers = 'active_containers';

    /** Part of ActiveContainers, with a limit of its own (ADR-022). */
    case WorkerContainers = 'worker_containers';

    case Schedules = 'schedules';

    case CustomDomains = 'custom_domains';

    /** Deployments queued or running at once. */
    case ActiveDeployments = 'active_deployments';

    /** Deployments that built an image in the last 60 minutes. */
    case BuildsPerHour = 'builds_per_hour';

    case Databases = 'databases';

    /** Size of all databases together. */
    case DatabaseStorage = 'database_storage';

    case Buckets = 'buckets';

    /** Sum of the bucket quotas: allocated, not used. */
    case BucketAllocation = 'bucket_allocation';

    /** What one bucket holds, of its own quota. */
    case BucketUsage = 'bucket_usage';

    case Valkeys = 'valkeys';

    /** Sum of the store sizes: allocated, not used. */
    case ValkeyAllocation = 'valkey_allocation';

    /** What one store holds, of its own `maxmemory`. */
    case ValkeyUsage = 'valkey_usage';

    /** Whether the figures are bytes; else they are a count. */
    public function isBytes(): bool
    {
        return match ($this) {
            self::DatabaseStorage, self::BucketAllocation, self::BucketUsage, self::ValkeyAllocation, self::ValkeyUsage => true,
            default => false,
        };
    }
}
