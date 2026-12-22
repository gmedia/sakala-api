<?php

declare(strict_types=1);

namespace App\Data\System;

use App\Enums\PlatformCheckStatus;
use Carbon\CarbonImmutable;

/**
 * The report of `platform:health`. Its JSON is a contract with the alert
 * script in sakala-deployment: docs/PLATFORM_HEALTH.md and
 * docs/schemas/platform-health-v1.json.
 */
final readonly class PlatformHealthData
{
    /** Raised only when a field is removed, renamed, or changes type; new fields and checks keep it. */
    public const SCHEMA_VERSION = 1;

    /** @param  non-empty-array<string, PlatformCheckData>  $checks  Keyed by check name. */
    public function __construct(
        public CarbonImmutable $checkedAt,
        public array $checks,
    ) {}

    /** `problem` when any check found a problem or could not run, else `ok`. */
    public function status(): PlatformCheckStatus
    {
        foreach ($this->checks as $check) {
            if ($check->status->needsAttention()) {
                return PlatformCheckStatus::Problem;
            }
        }

        return PlatformCheckStatus::Ok;
    }

    /** Whether every check could run, whatever it found. */
    public function isComplete(): bool
    {
        foreach ($this->checks as $check) {
            if ($check->status === PlatformCheckStatus::Error) {
                return false;
            }
        }

        return true;
    }

    /** @return array{schema_version: int, status: string, checked_at: string, checks: array<string, array<string, mixed>>} */
    public function toArray(): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'status' => $this->status()->value,
            'checked_at' => $this->checkedAt->toIso8601ZuluString(),
            'checks' => array_map(static fn (PlatformCheckData $check): array => $check->toArray(), $this->checks),
        ];
    }
}
