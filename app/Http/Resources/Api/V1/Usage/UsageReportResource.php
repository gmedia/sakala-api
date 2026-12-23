<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Usage;

use App\Data\Admin\TimeRangeData;
use App\Data\Usage\ComputeUsageData;
use App\Data\Usage\StorageUsageData;
use App\Data\Usage\UsageReportData;
use App\Enums\UsageDayState;
use App\Services\Usage\UsagePolicy;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What the workspace and project usage answers share.
 *
 * @property UsageReportData $resource
 */
abstract class UsageReportResource extends JsonResource
{
    /** @return array{from: string, to: string, timezone: string, is_final: bool, closed_days: int, metered_days: int, pending_days: int, missed_days: int, unavailable_days: int} */
    protected function period(): array
    {
        $report = $this->resource;

        return [
            'from' => $report->period->from->date,
            'to' => $report->period->to->date,
            'timezone' => TimeRangeData::TIMEZONE,
            'is_final' => $report->isFinal(),
            'closed_days' => $report->daysIn(UsageDayState::Closed),
            'metered_days' => $report->daysIn(UsageDayState::Metered),
            'pending_days' => $report->daysIn(UsageDayState::Pending),
            'missed_days' => $report->daysIn(UsageDayState::Missed),
            'unavailable_days' => $report->daysIn(UsageDayState::Unavailable),
        ];
    }

    /** @return array{web_container_minutes: int, worker_container_minutes: int, job_seconds: int, build_seconds: int, memory_mb_minutes: int, cpu_core_minutes: float, coverage_ratio: float|null, is_complete: bool|null} */
    protected static function compute(ComputeUsageData $usage): array
    {
        return [
            'web_container_minutes' => $usage->webContainerMinutes,
            'worker_container_minutes' => $usage->workerContainerMinutes,
            'job_seconds' => $usage->jobSeconds,
            'build_seconds' => $usage->buildSeconds,
            'memory_mb_minutes' => $usage->memoryMbMinutes,
            'cpu_core_minutes' => $usage->cpuCoreMinutes,
            'coverage_ratio' => $usage->coverageRatio,
            'is_complete' => UsagePolicy::isComplete($usage->coverageRatio),
        ];
    }

    /** @return array{web_container_minutes: int, worker_container_minutes: int, job_seconds: int, build_seconds: int, memory_mb_minutes: int, cpu_core_minutes: float, coverage_ratio: float|null, is_complete: bool|null, incomplete_days: int} */
    protected static function computeTotal(ComputeUsageData $usage): array
    {
        return [...self::compute($usage), 'incomplete_days' => $usage->incompleteDays];
    }

    /** @return array{database: array{bytes_max: int|null, byte_hours: int|null}|null, bucket: array{bytes_max: int|null, byte_hours: int|null}|null, valkey: array{used_bytes_max: int|null, reserved_byte_hours: int|null}|null, coverage_ratio: float, is_complete: bool} */
    protected static function storage(StorageUsageData $usage): array
    {
        return [
            'database' => $usage->database === null ? null : [
                'bytes_max' => $usage->database->bytesMax,
                'byte_hours' => $usage->database->byteHours,
            ],
            'bucket' => $usage->bucket === null ? null : [
                'bytes_max' => $usage->bucket->bytesMax,
                'byte_hours' => $usage->bucket->byteHours,
            ],
            'valkey' => $usage->valkey === null ? null : [
                'used_bytes_max' => $usage->valkey->bytesMax,
                'reserved_byte_hours' => $usage->valkey->byteHours,
            ],
            'coverage_ratio' => $usage->coverageRatio,
            'is_complete' => UsagePolicy::isComplete($usage->coverageRatio) === true,
        ];
    }

    /** @return array{database: array{bytes_max: int|null, byte_hours: int|null}|null, bucket: array{bytes_max: int|null, byte_hours: int|null}|null, valkey: array{used_bytes_max: int|null, reserved_byte_hours: int|null}|null, coverage_ratio: float, is_complete: bool, incomplete_days: int} */
    protected static function storageTotal(StorageUsageData $usage): array
    {
        return [...self::storage($usage), 'incomplete_days' => $usage->incompleteDays];
    }
}
