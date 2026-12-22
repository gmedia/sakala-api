<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ApiTokenScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;

/**
 * A personal access token (api #130): Sanctum's model with the workspace it
 * is bound to and the latest use. Registered with
 * Sanctum::usePersonalAccessTokenModel(), so `User::tokens()` and bearer
 * authentication use it. Only the SHA-256 of the plaintext is stored
 * (`token`, hidden); the plaintext is shown once, when it is made.
 *
 * @property int $id
 * @property string $tokenable_type
 * @property int $tokenable_id
 * @property string|null $workspace_id Required for every token issued; a null one is refused at authentication.
 * @property string $name
 * @property string $token SHA-256 of the plaintext.
 * @property array<int, string>|null $abilities The ApiTokenScope values.
 * @property CarbonImmutable|null $last_used_at
 * @property string|null $last_used_ip
 * @property string|null $last_used_user_agent
 * @property CarbonImmutable|null $expires_at Required for every token issued; a null one is refused at authentication.
 * @property CarbonImmutable|null $created_at Reset when the token is regenerated.
 * @property CarbonImmutable|null $updated_at
 * @property-read Workspace|null $workspace
 */
class PersonalAccessToken extends SanctumPersonalAccessToken
{
    /** @var list<string> */
    protected $fillable = [
        'name',
        'token',
        'abilities',
        'expires_at',
        'workspace_id',
    ];

    /** @var list<string> */
    protected $hidden = [
        'token',
    ];

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return list<ApiTokenScope> */
    public function scopes(): array
    {
        return ApiTokenScope::fromAbilities($this->abilities);
    }

    /**
     * Whether the token holds `$ability`, one of the ApiTokenScope values.
     * Unlike Sanctum's, `*` grants nothing and an unknown value is never
     * granted: a token can only do what one of its known scopes allows.
     *
     * @param  mixed  $ability  Sanctum passes the route's `abilities:` value.
     */
    public function can($ability): bool
    {
        return is_string($ability) && in_array($ability, ApiTokenScope::toAbilities($this->scopes()), true);
    }

    /**
     * @param  mixed  $ability
     */
    public function cant($ability): bool
    {
        return ! $this->can($ability);
    }

    /** A token without an expiry counts as expired: none is ever issued that way. */
    public function isExpired(): bool
    {
        return $this->expires_at === null || $this->expires_at->isPast();
    }

    /**
     * Tokens that have not expired yet, which count toward the per-user limit.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeUnexpired(Builder $query): Builder
    {
        return $query->where('expires_at', '>', now());
    }

    /**
     * The tokens of one user.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOwnedBy(Builder $query, User $user): Builder
    {
        return $query->where('tokenable_type', $user->getMorphClass())->where('tokenable_id', $user->getKey());
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'abilities' => 'json',
            'last_used_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
