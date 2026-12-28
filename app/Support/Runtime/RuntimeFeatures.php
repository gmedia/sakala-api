<?php

declare(strict_types=1);

namespace App\Support\Runtime;

use App\Services\Abuse\AbuseReportRules;
use App\Services\ApiToken\ApiTokenPolicy;
use App\Services\Auth\TwoFactorPolicy;
use App\Services\CustomDomain\CustomDomainPolicy;
use App\Services\Deployment\RuntimeLogPolicy;
use App\Services\Institution\CampusVerificationPolicy;
use App\Services\Learn\ClassroomRules;
use App\Services\Uptime\UptimePolicy;
use App\Services\Usage\UsagePolicy;

/**
 * Feature flags of ADR-022 to ADR-026, off by default so an installation
 * changes nothing until an operator turns them on (`SAKALA_WORKERS_ENABLED`,
 * `SAKALA_SCHEDULES_ENABLED`, `SAKALA_VALKEY_ENABLED`,
 * `SAKALA_CUSTOM_DOMAINS_ENABLED`, `SAKALA_CAMPUS_VERIFICATION_ENABLED`,
 * `SAKALA_LEARN_ENABLED`), runtime log search
 * (`SAKALA_RUNTIME_LOG_SEARCH_ENABLED`), uptime alerts
 * (`SAKALA_UPTIME_ALERTS_ENABLED`), static sites without a container
 * (`SAKALA_STATIC_FILES_ENABLED`, no endpoint of its own), personal
 * access tokens (`SAKALA_API_TOKENS_ENABLED`, api #130), enrolment in
 * two-factor authentication (`SAKALA_TWO_FACTOR_ENABLED`), usage metering
 * (`SAKALA_USAGE_METERING_ENABLED`), and abuse reports
 * (`SAKALA_ABUSE_REPORTS_ENABLED`).
 */
final class RuntimeFeatures
{
    /** Route middleware parameter of EnsureRuntimeFeatureEnabled for worker processes. */
    public const WORKERS = 'workers';

    /** Route middleware parameter of EnsureRuntimeFeatureEnabled for scheduled jobs. */
    public const SCHEDULES = 'schedules';

    /** Route middleware parameter of EnsureRuntimeFeatureEnabled for managed Valkey (ADR-023). */
    public const VALKEY = 'valkey';

    /** Route middleware parameter of EnsureRuntimeFeatureEnabled for custom domains (ADR-024). */
    public const CUSTOM_DOMAINS = 'custom-domains';

    /** Route middleware parameter of EnsureRuntimeFeatureEnabled for campus email verification (ADR-025). */
    public const CAMPUS_VERIFICATION = 'campus-verification';

    /** Route middleware parameter of EnsureRuntimeFeatureEnabled for Sakala Learn (ADR-026). */
    public const LEARN = 'learn';

    /** Route middleware parameter of EnsureRuntimeFeatureEnabled for runtime log search. */
    public const RUNTIME_LOG_SEARCH = 'runtime-log-search';

    /** Route middleware parameter of EnsureRuntimeFeatureEnabled for uptime alerts. */
    public const UPTIME = 'uptime';

    /** Route middleware parameter of EnsureRuntimeFeatureEnabled for personal access tokens (api #130). */
    public const API_TOKENS = 'api-tokens';

    /** Route middleware parameter of EnsureRuntimeFeatureEnabled for enrolling in two-factor authentication. */
    public const TWO_FACTOR = 'two-factor';

    /** Route middleware parameter of EnsureRuntimeFeatureEnabled for reading metered usage. */
    public const USAGE_METERING = 'usage-metering';

    /** Route middleware parameter of EnsureRuntimeFeatureEnabled for abuse reports. */
    public const ABUSE_REPORTS = 'abuse-reports';

    public static function workersEnabled(): bool
    {
        return config('sakala.workers.enabled') === true;
    }

    public static function schedulesEnabled(): bool
    {
        return config('sakala.schedules.enabled') === true;
    }

    public static function valkeyEnabled(): bool
    {
        return config('sakala.valkey.enabled') === true;
    }

    public static function customDomainsEnabled(): bool
    {
        return CustomDomainPolicy::enabled();
    }

    public static function campusVerificationEnabled(): bool
    {
        return CampusVerificationPolicy::enabled();
    }

    public static function learnEnabled(): bool
    {
        return ClassroomRules::enabled();
    }

    public static function runtimeLogSearchEnabled(): bool
    {
        return RuntimeLogPolicy::enabled();
    }

    public static function uptimeEnabled(): bool
    {
        return UptimePolicy::enabled();
    }

    /**
     * Whether personal access tokens may be managed and used. Off, every
     * bearer token is refused at authentication (ApiTokenAuthentication).
     */
    public static function apiTokensEnabled(): bool
    {
        return ApiTokenPolicy::enabled();
    }

    /** Whether accounts may enrol; see User::hasTwoFactorEnabled() for whether one has to pass a challenge. */
    public static function twoFactorEnabled(): bool
    {
        return TwoFactorPolicy::enabled();
    }

    public static function usageMeteringEnabled(): bool
    {
        return UsagePolicy::enabled();
    }

    public static function abuseReportsEnabled(): bool
    {
        return AbuseReportRules::enabled();
    }

    /**
     * Whether DeployProject asks a node with AgentNode::STATIC_FILES_CAPABILITY
     * to serve a static site as files (AgentCommandPayloadMaterializer).
     */
    public static function staticFilesEnabled(): bool
    {
        return config('sakala.static_files.enabled') === true;
    }

    public static function enabled(string $feature): bool
    {
        return match ($feature) {
            self::WORKERS => self::workersEnabled(),
            self::SCHEDULES => self::schedulesEnabled(),
            self::VALKEY => self::valkeyEnabled(),
            self::CUSTOM_DOMAINS => self::customDomainsEnabled(),
            self::CAMPUS_VERIFICATION => self::campusVerificationEnabled(),
            self::LEARN => self::learnEnabled(),
            self::RUNTIME_LOG_SEARCH => self::runtimeLogSearchEnabled(),
            self::UPTIME => self::uptimeEnabled(),
            self::API_TOKENS => self::apiTokensEnabled(),
            self::TWO_FACTOR => self::twoFactorEnabled(),
            self::USAGE_METERING => self::usageMeteringEnabled(),
            self::ABUSE_REPORTS => self::abuseReportsEnabled(),
            default => false,
        };
    }
}
