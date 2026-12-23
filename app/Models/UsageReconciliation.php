<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UsageReconciliationMetric;
use App\Enums\UsageReconciliationStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * What metering counted on one node and day, next to what the node itself
 * showed (docs/USAGE_METERING.md). Holds no project or workspace.
 *
 * @property int $id
 * @property string $day `YYYY-MM-DD`, WIB.
 * @property string $agent_node_id
 * @property UsageReconciliationMetric $metric
 * @property float|null $metered
 * @property float|null $observed
 * @property float|null $observed_margin How far `observed` may be off, in its unit; null for a metric it is not estimated for, and on days closed before it existed.
 * @property float|null $variance_ratio Difference over `observed`, at most 9999; null when a side is unknown or only `observed` is zero.
 * @property float $coverage_ratio
 * @property UsageReconciliationStatus $status
 */
#[Fillable(['day', 'agent_node_id', 'metric', 'metered', 'observed', 'observed_margin', 'variance_ratio', 'coverage_ratio', 'status'])]
class UsageReconciliation extends Model
{
    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'metric' => UsageReconciliationMetric::class,
            'metered' => 'float',
            'observed' => 'float',
            'observed_margin' => 'float',
            'variance_ratio' => 'float',
            'coverage_ratio' => 'float',
            'status' => UsageReconciliationStatus::class,
        ];
    }
}
