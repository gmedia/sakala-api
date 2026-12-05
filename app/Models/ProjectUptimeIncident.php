<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UptimeFailureReason;
use App\Enums\UptimeIncidentEndReason;
use Carbon\CarbonImmutable;
use Database\Factories\ProjectUptimeIncidentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One time a project's app did not answer its uptime checks: from the first
 * failed check of the run that made it `down` to the check that made it `up`
 * again, or until checking stopped.
 *
 * @property string $id
 * @property string $project_id
 * @property string|null $deployment_id The active deployment when it started.
 * @property CarbonImmutable $started_at The first failed check.
 * @property CarbonImmutable|null $ended_at
 * @property UptimeFailureReason $reason Why the check that opened it failed.
 * @property int|null $status_code
 * @property CarbonImmutable|null $notified_at When the down email went to at least one recipient.
 * @property CarbonImmutable|null $recovery_notified_at When the recovery email was asked for.
 * @property UptimeIncidentEndReason|null $ended_reason
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'project_id',
    'deployment_id',
    'started_at',
    'ended_at',
    'reason',
    'status_code',
    'notified_at',
    'recovery_notified_at',
    'ended_reason',
])]
class ProjectUptimeIncident extends Model
{
    /** @use HasFactory<ProjectUptimeIncidentFactory> */
    use HasFactory, HasUuids;

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<Deployment, $this> */
    public function deployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'reason' => UptimeFailureReason::class,
            'ended_reason' => UptimeIncidentEndReason::class,
            'status_code' => 'integer',
            'started_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'notified_at' => 'immutable_datetime',
            'recovery_notified_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
