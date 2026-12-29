<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The one campus invitation email of an account (ADR-025). The row is written
 * before the email is queued, and markSent() lets one job send it, so it is
 * sent at most once, whatever crashes or is retried afterwards.
 *
 * @property int $user_id
 * @property CarbonImmutable|null $queued_at When the email was queued.
 * @property CarbonImmutable|null $sent_at Right before the email was handed to the mail server; null when that never happened.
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

    /**
     * Claims the one sending of the invitation of $userId. False when it was
     * sent, or may have been, or the account objected.
     */
    public static function markSent(int $userId): bool
    {
        return self::query()->whereKey($userId)->whereNull('sent_at')->whereNull('opted_out_at')->update(['sent_at' => now()]) === 1;
    }

    /** Forgets a queued email that was held back, so a later run may invite the account after all. */
    public static function forgetUnsent(int $userId): void
    {
        self::query()->whereKey($userId)->whereNull('sent_at')->whereNull('opted_out_at')->delete();
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'queued_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'opted_out_at' => 'immutable_datetime',
        ];
    }
}
