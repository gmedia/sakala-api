<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AbuseReportEventType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line in the timeline of an abuse report. Append-only.
 *
 * @property int $id
 * @property string $abuse_report_id
 * @property AbuseReportEventType $type
 * @property int|null $actor_id Null for the public form, and for an account that is gone.
 * @property string|null $note Encrypted. For admins only; may name the reporter.
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable $created_at
 */
#[Fillable(['abuse_report_id', 'type', 'actor_id', 'note', 'metadata'])]
class AbuseReportEvent extends Model
{
    public const UPDATED_AT = null;

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type' => AbuseReportEventType::class,
            'note' => 'encrypted',
            'metadata' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }
}
