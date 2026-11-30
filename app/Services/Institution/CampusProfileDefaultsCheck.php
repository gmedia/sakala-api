<?php

declare(strict_types=1);

namespace App\Services\Institution;

use App\Data\Runtime\WorkspaceLimitsData;
use App\Models\LimitProfile;
use App\Services\Runtime\PilotRuntimeLimitService;

/**
 * Finds the limits the campus profile would lower for a verified account
 * (ADR-025). The profile holds fixed numbers, so on an installation whose
 * defaults for an ordinary account are larger (the code defaults of 2
 * databases and 512 MB, say) verification would shrink the quota instead of
 * granting one. Both sides come from PilotRuntimeLimitService, the same place
 * the runtime reads, so the comparison never drifts from what a workspace
 * actually gets.
 */
final class CampusProfileDefaultsCheck
{
    public function __construct(
        private readonly PilotRuntimeLimitService $limits,
    ) {}

    /**
     * Every compared limit the profile sets below the default of an ordinary
     * account's personal workspace. A null base field follows that default,
     * so it never shows up here.
     *
     * @return list<array{field: string, default: int, profile: int}>
     */
    public function lowered(LimitProfile $profile): array
    {
        $defaults = self::compared($this->limits->personalLimitsUnder(null));
        $under = self::compared($this->limits->personalLimitsUnder($profile));
        $lowered = [];

        foreach ($defaults as $field => $default) {
            if ($under[$field] < $default) {
                $lowered[] = ['field' => $field, 'default' => $default, 'profile' => $under[$field]];
            }
        }

        return $lowered;
    }

    /**
     * The limits where a larger number gives the account more, keyed by the
     * profile field that sets them.
     *
     * @return array<string, int>
     */
    private static function compared(WorkspaceLimitsData $limits): array
    {
        return [
            'max_projects' => $limits->max_projects,
            'max_active_containers' => $limits->max_active_containers,
            'max_active_deployments' => $limits->max_active_deployments,
            'max_memory_mb' => $limits->max_memory_mb,
            'max_cpu_millis' => $limits->max_cpu_millis,
            'max_databases' => $limits->max_databases,
            'max_database_storage_mb' => $limits->max_database_storage_mb,
            'max_valkeys' => $limits->max_valkeys,
            'max_valkey_memory_mb' => $limits->max_valkey_memory_mb,
            'max_buckets' => $limits->max_buckets,
            'max_bucket_storage_mb' => $limits->max_bucket_storage_mb,
        ];
    }
}
