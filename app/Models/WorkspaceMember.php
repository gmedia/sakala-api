<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\WorkspaceRole;
use App\Services\Auth\TwoFactorPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * @property string $id
 * @property string $workspace_id
 * @property int $user_id
 * @property WorkspaceRole $role
 * @property CarbonImmutable|null $owner_since When another owner made this member one; null for whoever created the workspace.
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['workspace_id', 'user_id', 'role', 'owner_since'])]
class WorkspaceMember extends Pivot
{
    use HasUuids;

    public $incrementing = false;

    protected $table = 'workspace_members';

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Memberships that open their workspace right now: all but those of
     * scopeAwaitingTwoFactor(). Read fresh in every query, so enrolling opens
     * a workspace, and losing the second factor closes it, on the next one.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeUsable(Builder $query): Builder
    {
        return TwoFactorPolicy::enabled()
            ? $query->whereNot(self::awaitingTwoFactor(...))
            : $query;
    }

    /**
     * Memberships closed until their holder turns on two-factor
     * authentication: the workspace requires it and the account has no
     * confirmed factor. None while SAKALA_TWO_FACTOR_ENABLED is off, because
     * nobody could enrol then.
     *
     * A class seat has no requirement of its own. The class staff reach it as
     * `viewer` through the team that hosts the class (ClassroomStaffAccess),
     * so for them that team's requirement counts; the participant, its
     * `owner`, is not a member of that team and is never asked.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeAwaitingTwoFactor(Builder $query): Builder
    {
        return TwoFactorPolicy::enabled()
            ? $query->where(self::awaitingTwoFactor(...))
            : $query->whereRaw('1 = 0');
    }

    /** @param  Builder<self>  $query */
    private static function awaitingTwoFactor(Builder $query): void
    {
        $query
            ->whereNotExists(static fn (QueryBuilder $factor) => $factor
                ->from('user_two_factor')
                ->whereColumn('user_two_factor.user_id', 'workspace_members.user_id')
                ->whereNotNull('user_two_factor.confirmed_at'))
            ->where(static fn (Builder $required) => $required
                ->whereExists(static fn (QueryBuilder $team) => $team
                    ->from('workspaces as requiring_teams')
                    ->whereColumn('requiring_teams.id', 'workspace_members.workspace_id')
                    ->whereNotNull('requiring_teams.two_factor_required_at'))
                ->orWhere(static fn (Builder $seat) => $seat
                    ->where('workspace_members.role', WorkspaceRole::Viewer->value)
                    ->whereExists(static fn (QueryBuilder $host) => $host
                        ->from('classroom_enrollments')
                        ->join('classrooms', 'classrooms.id', '=', 'classroom_enrollments.classroom_id')
                        ->join('workspaces as requiring_hosts', 'requiring_hosts.id', '=', 'classrooms.host_workspace_id')
                        ->whereColumn('classroom_enrollments.seat_workspace_id', 'workspace_members.workspace_id')
                        ->whereNotNull('requiring_hosts.two_factor_required_at'))));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'role' => WorkspaceRole::class,
            'owner_since' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
