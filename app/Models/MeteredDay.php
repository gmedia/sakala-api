<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UsageDayStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * The metering journal: one row per WIB day that was dealt with. A day without
 * a row has not been metered (yet). The row is locked while its day is
 * written, so two runs never write one day at the same time.
 *
 * @property string $day `YYYY-MM-DD`, WIB.
 * @property UsageDayStatus $status
 * @property int $storage_hours Hours of the day with a storage snapshot, 0 to 24.
 * @property CarbonImmutable $computed_at
 * @property CarbonImmutable|null $closed_at
 */
#[Fillable(['day', 'status', 'storage_hours', 'computed_at', 'closed_at'])]
class MeteredDay extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'usage_days';

    protected $primaryKey = 'day';

    protected $keyType = 'string';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => UsageDayStatus::class,
            'storage_hours' => 'integer',
            'computed_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
        ];
    }
}
