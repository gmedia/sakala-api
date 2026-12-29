<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\InstitutionVerificationStatus;
use Carbon\CarbonImmutable;
use Database\Factories\InstitutionVerificationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One claim of a campus email address by an account (ADR-025). The benefit
 * lands on the account's personal workspace. Partial unique indexes keep an
 * address active on one account, one active claim per account, and one
 * pending claim per account.
 *
 * @property string $id
 * @property int $user_id
 * @property string $kind Always `campus_email` for now (InstitutionVerification::KIND_CAMPUS_EMAIL).
 * @property InstitutionVerificationStatus $status
 * @property string|null $email The address as typed, normalized; cleared when the claim ends.
 * @property string|null $canonical_email Local part without `+tag`, then `@host`; cleared when the claim ends.
 * @property string $institution_domain Registrable domain under the allowed suffix, for example `kampus.ac.id`.
 * @property string|null $code_hash HMAC-SHA256 of the 6-digit code; never the code.
 * @property CarbonImmutable|null $code_expires_at
 * @property int $code_attempts Wrong codes typed for the current code.
 * @property CarbonImmutable|null $code_sent_at
 * @property CarbonImmutable|null $verified_at When the mailbox was last proven: by the code, or by the button that verified a new account's login email.
 * @property CarbonImmutable|null $verified_until
 * @property CarbonImmutable|null $grace_ends_at Set when the claim enters `grace`.
 * @property CarbonImmutable|null $ended_at When it became `expired`, `released`, or `revoked`.
 * @property string|null $revoked_reason
 * @property string|null $revoked_email_hash HMAC-SHA256 of the canonical address of a revoked claim; the account cannot claim it again while `reclaim_allowed_at` is null.
 * @property CarbonImmutable|null $reclaim_allowed_at When an admin let the account claim the revoked address again.
 * @property bool $is_renewal Confirmed while the account already held an active claim.
 * @property CarbonImmutable|null $reminded_30_days_at
 * @property CarbonImmutable|null $reminded_7_days_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'user_id',
    'kind',
    'status',
    'email',
    'canonical_email',
    'institution_domain',
    'code_hash',
    'code_expires_at',
    'code_attempts',
    'code_sent_at',
    'verified_at',
    'verified_until',
    'grace_ends_at',
    'ended_at',
    'revoked_reason',
    'revoked_email_hash',
    'reclaim_allowed_at',
    'is_renewal',
    'reminded_30_days_at',
    'reminded_7_days_at',
])]
class InstitutionVerification extends Model
{
    /** @use HasFactory<InstitutionVerificationFactory> */
    use HasFactory, HasUuids;

    /** The only kind in v1: a personal campus email. School kinds may follow (ADR-025, section 11). */
    public const KIND_CAMPUS_EMAIL = 'campus_email';

    /** Never serialized: the code hash proves the mailbox; the email hash is matched only on the server. */
    protected $hidden = ['code_hash', 'revoked_email_hash'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', InstitutionVerificationStatus::activeValues());
    }

    /**
     * Whether an admin revoked a claim of this address (by its hash) for this
     * account and has not allowed it again.
     */
    public static function reclaimBlocked(int $userId, string $emailHash): bool
    {
        return self::query()
            ->where('user_id', $userId)
            ->where('status', InstitutionVerificationStatus::Revoked)
            ->where('revoked_email_hash', $emailHash)
            ->whereNull('reclaim_allowed_at')
            ->exists();
    }

    /** Whether this revoked claim still keeps its account from claiming the same address. */
    public function blocksReclaim(): bool
    {
        return $this->status === InstitutionVerificationStatus::Revoked
            && $this->revoked_email_hash !== null
            && $this->reclaim_allowed_at === null;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => InstitutionVerificationStatus::class,
            'code_attempts' => 'integer',
            'is_renewal' => 'boolean',
            'reclaim_allowed_at' => 'immutable_datetime',
            'code_expires_at' => 'immutable_datetime',
            'code_sent_at' => 'immutable_datetime',
            'verified_at' => 'immutable_datetime',
            'verified_until' => 'immutable_datetime',
            'grace_ends_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'reminded_30_days_at' => 'immutable_datetime',
            'reminded_7_days_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
