<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * A limit of the personal workspace that moving a project out of a class
 * seat must fit (ADR-026, slice A5), in `PROJECT_MOVE_QUOTA_EXCEEDED`.
 * Counts are numbers of things; the three `_mb` ones are megabytes.
 */
enum ProjectMoveResource: string
{
    /** `max_projects`: the project itself. */
    case Projects = 'projects';

    /** `max_active_containers`: the containers the project runs now (replicas and workers); 0 when it sleeps. */
    case ActiveContainers = 'active_containers';

    /** `max_worker_containers`: the worker containers it runs now (ADR-022). */
    case WorkerContainers = 'worker_containers';

    /** `max_schedules`: its enabled schedules (ADR-022). */
    case Schedules = 'schedules';

    /** `max_custom_domains`: its custom domains (ADR-024). */
    case CustomDomains = 'custom_domains';

    /** `max_databases`: the managed database attached to it, which moves along (ADR-020). */
    case Databases = 'databases';

    /** `max_database_storage_mb`: the reported size of that database, rounded up to a whole MB. */
    case DatabaseStorageMb = 'database_storage_mb';

    /** `max_buckets`: the managed bucket attached to it (ADR-021). */
    case Buckets = 'buckets';

    /** `max_bucket_storage_mb`: the quota that bucket reserves. */
    case BucketStorageMb = 'bucket_storage_mb';

    /** `max_valkeys`: the managed Valkey store attached to it (ADR-023). */
    case Valkeys = 'valkeys';

    /** `max_valkey_memory_mb`: the memory that store reserves. */
    case ValkeyMemoryMb = 'valkey_memory_mb';
}
