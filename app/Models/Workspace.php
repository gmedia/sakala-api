<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DeploymentStatus;
use App\Enums\LimitProfileSource;
use App\Enums\WorkspaceRole;
use App\Enums\WorkspaceType;
use App\Exceptions\TwoFactor\WorkspaceTwoFactorRequiredException;
use App\Services\Auth\TwoFactorPolicy;
use Carbon\CarbonImmutable;
use Database\Factories\WorkspaceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;

/**
 * Owns projects. Every user has exactly one personal workspace; a team is a
 * workspace of type `team` with members in roles; a class seat (`class_seat`,
 * ADR-026) belongs to one participant of a class, with the class staff as
 * viewers. Limits count per workspace.
 *
 * @property string $id
 * @property string $name
 * @property string $slug
 * @property WorkspaceType $type
 * @property int|null $personal_user_id
 * @property string|null $limit_profile_id
 * @property LimitProfileSource|null $limit_profile_source Who attached the profile; null without one (ADR-025).
 * @property CarbonImmutable|null $database_storage_warned_at When owners and members were told the workspace's databases passed 80 % of the storage quota; cleared below it.
 * @property CarbonImmutable|null $two_factor_required_at Since when a team requires two-factor authentication of its members; null when it does not, and on every other type.
 * @property CarbonImmutable|null $database_exports_blocked_at Since when database exports are closed because of a suspended project (DatabaseExportBlock); null while they are open.
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property WorkspaceMember|null $membership Present when loaded through User::workspaces().
 * @property int|null $projects_count Present after withSummaryCounts().
 * @property int|null $active_deployments_count Present after withSummaryCounts().
 * @property-read Classroom|null $seatClassroom The class of a class seat (ADR-026); null for every other type.
 */
#[Fillable(['name', 'slug', 'type', 'personal_user_id', 'limit_profile_id', 'limit_profile_source'])]
class Workspace extends Model
{
    /** @use HasFactory<WorkspaceFactory> */
    use HasFactory, HasUuids;

    /** On seatClassroom(): the status of the enrollment that owns the seat. */
    public const SEAT_STATUS_ATTRIBUTE = 'seat_enrollment_status';

    /** On seatClassroom(): when a teacher removed the participant, or null. */
    public const SEAT_REMOVED_AT_ATTRIBUTE = 'seat_removed_at';

    /** Set by withTwoFactorStateOf(). */
    public const string AWAITS_TWO_FACTOR_ATTRIBUTE = 'awaits_two_factor';

    public function isPersonal(): bool
    {
        return $this->type === WorkspaceType::Personal;
    }

    /** A participant's class seat (ADR-026): its members change only through the class. */
    public function isClassSeat(): bool
    {
        return $this->type === WorkspaceType::ClassSeat;
    }

    /**
     * The role that lets this user use the workspace, read fresh like
     * roleOf(). What every policy asks: a member whose second factor is
     * missing where the workspace requires one is told so instead of getting
     * a role. Null for someone who is not a member, who learns nothing.
     *
     * @throws WorkspaceTwoFactorRequiredException
     */
    public function authorizedRoleOf(User $user): ?WorkspaceRole
    {
        $member = WorkspaceMember::query()
            ->where('workspace_id', $this->id)
            ->where('user_id', $user->id)
            ->usable()
            ->first(['id', 'role']);

        if ($member === null) {
            $this->ensureTwoFactorOf($user);
        }

        return $member?->role;
    }

    /**
     * Refuses a member whose access waits for a second factor.
     *
     * @throws WorkspaceTwoFactorRequiredException
     */
    public function ensureTwoFactorOf(User $user): void
    {
        if ($this->awaitsTwoFactorOf($user)) {
            throw new WorkspaceTwoFactorRequiredException($this);
        }
    }

    /** Whether this user is a member, and shut out until they turn on two-factor authentication. */
    public function awaitsTwoFactorOf(User $user): bool
    {
        return TwoFactorPolicy::enabled() && WorkspaceMember::query()
            ->where('workspace_id', $this->id)
            ->where('user_id', $user->id)
            ->awaitingTwoFactor()
            ->exists();
    }

    /**
     * The user's role here, read fresh: access is lost the moment a membership
     * changes, so this is never cached across requests. Says who someone is
     * in the workspace, not that they may use it now: to authorize, call
     * authorizedRoleOf(). tests/Unit/WorkspaceRoleUsageTest.php lists who may
     * call this one, and why.
     */
    public function roleOf(User $user): ?WorkspaceRole
    {
        return WorkspaceMember::query()
            ->where('workspace_id', $this->id)
            ->where('user_id', $user->id)
            ->first(['id', 'role'])
            ?->role;
    }

    /**
     * People who can act on the workspace's projects: owners and members. They
     * receive project notifications; viewers only read.
     *
     * @return Collection<int, User>
     */
    public function projectManagers(): Collection
    {
        return User::query()
            ->whereIn('id', WorkspaceMember::query()
                ->select('user_id')
                ->where('workspace_id', $this->id)
                ->whereIn('role', WorkspaceRole::projectManagerValues()))
            ->orderBy('id')
            ->get();
    }

    /**
     * The workspace's owners; in a personal workspace, its user. They hear about
     * problems on every project of the workspace by email.
     *
     * @return Collection<int, User>
     */
    public function owners(): Collection
    {
        return User::query()
            ->whereIn('id', WorkspaceMember::query()
                ->select('user_id')
                ->where('workspace_id', $this->id)
                ->where('role', WorkspaceRole::Owner->value))
            ->orderBy('id')
            ->get();
    }

    /** @return HasMany<WorkspaceMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(WorkspaceMember::class);
    }

    /** @return BelongsToMany<User, $this, WorkspaceMember, 'membership'> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'workspace_members')
            ->using(WorkspaceMember::class)
            ->as('membership')
            ->withPivot(['id', 'role'])
            ->withTimestamps();
    }

    /** @return HasMany<Project, $this> */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /** @return HasManyThrough<Deployment, Project, $this> */
    public function deployments(): HasManyThrough
    {
        return $this->hasManyThrough(Deployment::class, Project::class);
    }

    /**
     * Counts WorkspaceResource shows, as two subqueries on the same select, so
     * a list of workspaces never costs a query per workspace. Deleted projects
     * waiting for purge are not counted; active deployments are the queued and
     * running ones the concurrent deployment limit counts.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeWithSummaryCounts(Builder $query): Builder
    {
        return $query->withCount(self::summaryCounts());
    }

    /**
     * Adds AWAITS_TWO_FACTOR_ATTRIBUTE, awaitsTwoFactorOf() for `$user`, as a
     * subquery, so a list of workspaces costs no query per workspace.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeWithTwoFactorStateOf(Builder $query, User $user): Builder
    {
        return $query->withExists(['members as '.self::AWAITS_TWO_FACTOR_ATTRIBUTE => static fn (Builder $members) => $members
            ->where('user_id', $user->id)
            ->scopes('awaitingTwoFactor')]);
    }

    /** For one workspace loaded without withSummaryCounts(). */
    public function loadSummaryCounts(): self
    {
        return $this->loadCount(self::summaryCounts());
    }

    /** @return array<int|string, string|callable> */
    private static function summaryCounts(): array
    {
        return [
            'projects',
            'deployments as active_deployments_count' => fn (Builder $deployments) => $deployments->whereIn('deployments.status', DeploymentStatus::activeCases()),
        ];
    }

    /**
     * The class a class seat belongs to (ADR-026), through the enrollment that
     * owns the seat (`classroom_enrollments.seat_workspace_id` is unique). No
     * row for any other type; WorkspaceResource only reads it for a class
     * seat, and lists load it with loadSeatClassrooms().
     *
     * The enrollment's `status` and `removed_at` come along in the same
     * query as SEAT_STATUS_ATTRIBUTE and SEAT_REMOVED_AT_ATTRIBUTE, so the
     * resource can say when a removed participant's seat goes (slice A5).
     *
     * @return HasOneThrough<Classroom, ClassroomEnrollment, $this>
     */
    public function seatClassroom(): HasOneThrough
    {
        return $this->hasOneThrough(Classroom::class, ClassroomEnrollment::class, 'seat_workspace_id', 'id', 'id', 'classroom_id')
            ->select('classrooms.*')
            ->addSelect([
                'classroom_enrollments.status as '.self::SEAT_STATUS_ATTRIBUTE,
                'classroom_enrollments.removed_at as '.self::SEAT_REMOVED_AT_ATTRIBUTE,
            ]);
    }

    /**
     * Loads seatClassroom() for the class seats among the workspaces in one
     * query, and in none when there is no class seat among them, so a list
     * costs the same number of queries however many seats it holds.
     *
     * @param  Collection<int, self>  $workspaces
     */
    public static function loadSeatClassrooms(Collection $workspaces): void
    {
        $workspaces->filter(static fn (self $workspace): bool => $workspace->isClassSeat())->load('seatClassroom');
    }

    /**
     * Managed buckets of the workspace, not counting deleted ones.
     *
     * @return HasMany<ManagedBucket, $this>
     */
    public function buckets(): HasMany
    {
        return $this->hasMany(ManagedBucket::class);
    }

    /**
     * Managed Valkey stores of the workspace, not counting deleted ones
     * (ADR-023). Also what `{valkey}` route bindings are scoped by.
     *
     * @return HasMany<ManagedValkey, $this>
     */
    public function valkeys(): HasMany
    {
        return $this->hasMany(ManagedValkey::class);
    }

    /**
     * Managed databases of the workspace, not counting dropped ones.
     *
     * @return HasMany<ManagedDatabase, $this>
     */
    public function databases(): HasMany
    {
        return $this->hasMany(ManagedDatabase::class);
    }

    /**
     * What quotas:check last saw of the workspace's quotas.
     *
     * @return HasMany<WorkspaceQuotaState, $this>
     */
    public function quotaStates(): HasMany
    {
        return $this->hasMany(WorkspaceQuotaState::class);
    }

    /** @return HasMany<WorkspaceInvitation, $this> */
    public function invitations(): HasMany
    {
        return $this->hasMany(WorkspaceInvitation::class);
    }

    /** @return BelongsTo<LimitProfile, $this> */
    public function limitProfile(): BelongsTo
    {
        return $this->belongsTo(LimitProfile::class);
    }

    /** @return BelongsTo<User, $this> */
    public function personalUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'personal_user_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type' => WorkspaceType::class,
            'limit_profile_source' => LimitProfileSource::class,
            'database_storage_warned_at' => 'immutable_datetime',
            'two_factor_required_at' => 'immutable_datetime',
            'database_exports_blocked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
