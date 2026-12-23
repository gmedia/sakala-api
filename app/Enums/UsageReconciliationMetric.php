<?php

declare(strict_types=1);

namespace App\Enums;

/** What usage metering compares per node and day (docs/USAGE_METERING.md). */
enum UsageReconciliationMetric: string
{
    case ContainerMinutes = 'container_minutes';
    case BuildSeconds = 'build_seconds';
    case DatabaseBytes = 'database_bytes';
    case BucketBytes = 'bucket_bytes';
}
