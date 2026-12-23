<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The TOTP secret of an account, one row at most. It counts as a second
 * factor only once `confirmed_at` is set; until then it is an enrolment
 * waiting for its first code, which `model:prune` deletes after it expires.
 *
 * @property int $user_id
 * @property string $secret Base32, encrypted at rest.
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $pending_expires_at Set only while `confirmed_at` is null.
 * @property int|null $last_used_step The newest TOTP time step already spent.
 * @property CarbonImmutable|null $recovery_codes_generated_at
 */
#[Fillable(['user_id', 'secret', 'confirmed_at', 'pending_expires_at', 'last_used_step', 'recovery_codes_generated_at'])]
#[Hidden(['secret'])]
final class UserTwoFactor extends Model
{
    use MassPrunable;

    /** Eager load of User::twoFactor() for showing only whether it is on and since when, without the secret. */
    public const string STATUS_RELATION = 'twoFactor:user_id,confirmed_at';

    protected $table = 'user_two_factor';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }

    public function isPendingEnrolment(): bool
    {
        return $this->confirmed_at === null && $this->pending_expires_at?->isFuture() === true;
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return self::query()->whereNull('confirmed_at')->where('pending_expires_at', '<=', now());
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'confirmed_at' => 'immutable_datetime',
            'pending_expires_at' => 'immutable_datetime',
            'last_used_step' => 'integer',
            'recovery_codes_generated_at' => 'immutable_datetime',
        ];
    }
}
