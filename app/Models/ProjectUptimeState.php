<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UptimeFailureReason;
use App\Enums\UptimeStatus;
use Carbon\CarbonImmutable;
use Database\Factories\ProjectUptimeStateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Where a project's app stands in the uptime state machine
 * (RecordWorkloadProbesAction): one row per project.
 *
 * @property string $project_id
 * @property UptimeStatus $status
 * @property string|null $deployment_id The deployment its last counted check was for.
 * @property int $consecutive_failures
 * @property int $consecutive_successes Counted up to UptimePolicy::successesBeforeRecovery() only.
 * @property CarbonImmutable|null $failing_since The first failed check of the current run of failures.
 * @property CarbonImmutable $status_since
 * @property CarbonImmutable $last_checked_at Written at most every UptimePolicy::STEADY_WRITE_SECONDS while nothing changes.
 * @property UptimeFailureReason|null $last_failure_reason
 * @property int|null $last_status_code
 * @property CarbonImmutable|null $last_failure_at
 * @property string|null $open_incident_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'project_id',
    'status',
    'deployment_id',
    'consecutive_failures',
    'consecutive_successes',
    'failing_since',
    'status_since',
    'last_checked_at',
    'last_failure_reason',
    'last_status_code',
    'last_failure_at',
    'open_incident_id',
])]
class ProjectUptimeState extends Model
{
    /** @use HasFactory<ProjectUptimeStateFactory> */
    use HasFactory;

    protected $primaryKey = 'project_id';

    protected $keyType = 'string';

    public $incrementing = false;

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<ProjectUptimeIncident, $this> */
    public function openIncident(): BelongsTo
    {
        return $this->belongsTo(ProjectUptimeIncident::class, 'open_incident_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => UptimeStatus::class,
            'consecutive_failures' => 'integer',
            'consecutive_successes' => 'integer',
            'failing_since' => 'immutable_datetime',
            'status_since' => 'immutable_datetime',
            'last_checked_at' => 'immutable_datetime',
            'last_failure_reason' => UptimeFailureReason::class,
            'last_status_code' => 'integer',
            'last_failure_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
