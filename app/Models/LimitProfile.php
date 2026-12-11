<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\LimitProfileGrant;
use Carbon\CarbonImmutable;
use Database\Factories\LimitProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Reusable resource limits attached to workspaces. Limits count per workspace,
 * never per member.
 *
 * @property string $id
 * @property string $name
 * @property LimitProfileGrant|null $automatic_grant Set on the one profile the API attaches on its own (ADR-025); never through the admin API.
 * @property int|null $max_projects Null follows the default of the workspace type, as without a profile (ADR-025).
 * @property int|null $max_active_containers Null follows the default of the workspace type.
 * @property int|null $max_active_deployments Null follows the default of the workspace type.
 * @property int|null $max_memory_mb Per project; null follows the default of the workspace type.
 * @property int|null $max_cpu_millis Per project; null follows the default of the workspace type.
 * @property int|null $max_builds_per_hour Deployments that build an image the workspace may create per rolling hour; one that reuses the live image does not count. Null follows the global setting (PilotRuntimeLimitService::maxBuildsPerHourFor()).
 * @property int|null $idle_sleep_minutes Null follows the global setting, 0 never sleeps, N sleeps after N idle minutes.
 * @property int|null $max_replicas Most replicas per project. Null allows one (Project::DEFAULT_REPLICAS), so replicas stay off unless an admin allows more.
 * @property string|null $default_region Region the workspace's projects run in unless a project sets its own; null for any region.
 * @property int|null $max_databases Managed databases the workspace may hold. Null follows `SAKALA_DATABASE_DEFAULT_MAX_COUNT`; 0 allows none.
 * @property int|null $max_database_storage_mb Total size of the workspace's managed databases, in MB. Null follows `SAKALA_DATABASE_DEFAULT_MAX_STORAGE_MB`; 0 allows none.
 * @property int|null $max_buckets Managed buckets the workspace may hold. Null follows `SAKALA_BUCKET_DEFAULT_MAX_COUNT`; 0 allows none.
 * @property int|null $max_bucket_storage_mb Sum of the workspace's bucket quotas, in MB. Null follows `SAKALA_BUCKET_DEFAULT_MAX_STORAGE_MB`; 0 allows no new allocation.
 * @property int|null $max_valkeys Managed Valkey stores the workspace may hold. Null follows `SAKALA_VALKEY_DEFAULT_MAX_COUNT`; 0 allows none.
 * @property int|null $max_valkey_memory_mb Sum of the workspace's store sizes (`maxmemory`), in MB. Null follows `SAKALA_VALKEY_DEFAULT_MAX_MEMORY_MB`; 0 allows no new allocation.
 * @property int|null $max_custom_domains Custom domains the workspace's projects may hold together (ADR-024). Null follows `SAKALA_CUSTOM_DOMAIN_DEFAULT_MAX_COUNT`; 0 allows none.
 * @property int|null $max_worker_containers Worker containers the workspace may run at once (ADR-022). Null follows `SAKALA_WORKER_DEFAULT_MAX_CONTAINERS`; 0 allows none.
 * @property int|null $max_schedules Enabled schedules the workspace may hold. Null follows `SAKALA_SCHEDULE_DEFAULT_MAX_COUNT`; 0 allows none.
 * @property int|null $min_schedule_interval_minutes Shortest gap between two slots of a schedule. Null follows `SAKALA_SCHEDULE_DEFAULT_MIN_INTERVAL_MINUTES`.
 * @property int|null $max_concurrent_job_runs Scheduled runs the workspace runs at once. Null follows `SAKALA_SCHEDULE_DEFAULT_MAX_CONCURRENT_RUNS`; 0 runs none.
 * @property int|null $max_classrooms Classes a team under this profile may hold, active and archived (ADR-026). Null follows `SAKALA_CLASSROOM_DEFAULT_MAX_COUNT` (0); only team workspaces host classes.
 * @property int|null $max_classroom_participants Active participants per class of such a host. Null follows `SAKALA_CLASSROOM_DEFAULT_MAX_PARTICIPANTS`.
 * @property string|null $classroom_seat_limit_profile_id Profile attached to every class seat made in such a host's classes; null leaves seats on the class seat defaults.
 * @property int|null $max_classroom_active_containers Running containers of all seats of one class together (ClassroomCapacity). Null follows `SAKALA_CLASSROOM_DEFAULT_MAX_ACTIVE_CONTAINERS`, else 3; 0 lets no seat container run.
 * @property int|null $max_classroom_builds_per_hour Builds of all seats of one class per rolling hour (ClassroomCapacity). Null follows `SAKALA_CLASSROOM_DEFAULT_MAX_BUILDS_PER_HOUR`, else 20; 0 turns the class limit off.
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'name',
    'max_projects',
    'max_active_containers',
    'max_active_deployments',
    'max_memory_mb',
    'max_cpu_millis',
    'max_builds_per_hour',
    'idle_sleep_minutes',
    'max_replicas',
    'default_region',
    'max_databases',
    'max_database_storage_mb',
    'max_buckets',
    'max_bucket_storage_mb',
    'max_valkeys',
    'max_valkey_memory_mb',
    'max_custom_domains',
    'max_worker_containers',
    'max_schedules',
    'min_schedule_interval_minutes',
    'max_concurrent_job_runs',
    'max_classrooms',
    'max_classroom_participants',
    'classroom_seat_limit_profile_id',
    'max_classroom_active_containers',
    'max_classroom_builds_per_hour',
])]
class LimitProfile extends Model
{
    /** @use HasFactory<LimitProfileFactory> */
    use HasFactory, HasUuids;

    /** Longest idle window a profile may set: one week. */
    public const MAX_IDLE_SLEEP_MINUTES = 7 * 24 * 60;

    /**
     * Most replicas per project a profile may allow. All replicas of a project
     * run on one node, which caps them again on its own side
     * (`SAKALA_MAX_REPLICAS_PER_PROJECT` on the agent).
     */
    public const MAX_REPLICAS_CEILING = 10;

    /** Most managed databases a profile may allow per workspace. */
    public const MAX_DATABASES_CEILING = 1000;

    /** Most managed database storage a profile may allow per workspace: 1 TB, in MB. */
    public const MAX_DATABASE_STORAGE_MB_CEILING = 1024 * 1024;

    /** Most managed buckets a profile may allow per workspace. */
    public const MAX_BUCKETS_CEILING = 100;

    /** Most bucket storage a profile may allocate per workspace: 1 TiB, in MB. */
    public const MAX_BUCKET_STORAGE_MB_CEILING = 1024 * 1024;

    /** Most managed Valkey stores a profile may allow per workspace. */
    public const MAX_VALKEYS_CEILING = 20;

    /** Most Valkey memory a profile may allocate per workspace, in MB: 20 stores of the agent's largest size. */
    public const MAX_VALKEY_MEMORY_MB_CEILING = self::MAX_VALKEYS_CEILING * ManagedValkey::AGENT_MAX_MEMORY_MB;

    /** Most custom domains a profile may allow per workspace. */
    public const MAX_CUSTOM_DOMAINS_CEILING = 100;

    /** Most worker containers a profile may allow per workspace. */
    public const MAX_WORKER_CONTAINERS_CEILING = 100;

    /** Most enabled schedules a profile may allow per workspace. */
    public const MAX_SCHEDULES_CEILING = 1000;

    /** Shortest minimum interval a profile may set: every minute. */
    public const MIN_SCHEDULE_INTERVAL_FLOOR = 1;

    /** Longest minimum interval a profile may set: one day. */
    public const MIN_SCHEDULE_INTERVAL_CEILING = 24 * 60;

    /** Most concurrent scheduled runs a profile may allow per workspace. */
    public const MAX_CONCURRENT_JOB_RUNS_CEILING = 100;

    /** Most classes a profile may allow per host. */
    public const MAX_CLASSROOMS_CEILING = 100;

    /** Most participants a profile may allow per class. */
    public const MAX_CLASSROOM_PARTICIPANTS_CEILING = 500;

    /** Most running containers or builds per hour a profile may allow per class. */
    public const MAX_CLASSROOM_CAPACITY_CEILING = 1000;

    /** The profile attached for this reason, if an operator installed it. */
    public static function forGrant(LimitProfileGrant $grant): ?self
    {
        return self::query()->where('automatic_grant', $grant->value)->first();
    }

    /**
     * The profile every class seat of a host under this profile gets (ADR-026).
     *
     * @return BelongsTo<self, $this>
     */
    public function classroomSeatProfile(): BelongsTo
    {
        return $this->belongsTo(self::class, 'classroom_seat_limit_profile_id');
    }

    /** @return HasMany<Workspace, $this> */
    public function workspaces(): HasMany
    {
        return $this->hasMany(Workspace::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'automatic_grant' => LimitProfileGrant::class,
            'max_projects' => 'integer',
            'max_active_containers' => 'integer',
            'max_active_deployments' => 'integer',
            'max_memory_mb' => 'integer',
            'max_cpu_millis' => 'integer',
            'max_builds_per_hour' => 'integer',
            'idle_sleep_minutes' => 'integer',
            'max_replicas' => 'integer',
            'max_databases' => 'integer',
            'max_database_storage_mb' => 'integer',
            'max_buckets' => 'integer',
            'max_bucket_storage_mb' => 'integer',
            'max_valkeys' => 'integer',
            'max_valkey_memory_mb' => 'integer',
            'max_custom_domains' => 'integer',
            'max_worker_containers' => 'integer',
            'max_schedules' => 'integer',
            'min_schedule_interval_minutes' => 'integer',
            'max_concurrent_job_runs' => 'integer',
            'max_classrooms' => 'integer',
            'max_classroom_participants' => 'integer',
            'max_classroom_active_containers' => 'integer',
            'max_classroom_builds_per_hour' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
