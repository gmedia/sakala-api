<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The one campus invitation email of an account (ADR-025). The row is written
 * before the email is queued and stays, so the email is sent at most once,
 * whatever crashes afterwards.
 *
 * @property int $user_id
 * @property CarbonImmutable|null $sent_at When the email was handed to the mail queue; null when it was held back in the end, or never queued.
 * @property CarbonImmutable|null $opted_out_at When the account's objection was recorded.
 */
class CampusInvitation extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'user_id';

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'sent_at' => 'immutable_datetime',
            'opted_out_at' => 'immutable_datetime',
        ];
    }
}
