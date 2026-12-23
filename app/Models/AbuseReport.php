<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AbuseReportCategory;
use App\Enums\AbuseReportSeverity;
use App\Enums\AbuseReportSource;
use App\Enums\AbuseReportStatus;
use App\Enums\AppealDecision;
use Carbon\CarbonImmutable;
use Database\Factories\AbuseReportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One report of abuse, or one appeal against a suspension (docs/ABUSE.md). A
 * report is for admins only: the people of the project never learn that it
 * exists, let alone who wrote it. They see their appeals through
 * SuspensionAppealResource. Rows
 * change under a row lock, taken after every other lock (AbuseReportJournal).
 *
 * @property string $id
 * @property string $reference What the reporter quotes; see AbuseReference.
 * @property AbuseReportSource $source
 * @property AbuseReportCategory $category
 * @property AbuseReportStatus $status
 * @property AbuseReportSeverity|null $severity
 * @property string|null $target_url Encrypted. Untrusted text; never requested by the API.
 * @property string|null $target_host
 * @property string|null $project_id
 * @property string|null $workspace_id The workspace that had the project when it was matched; may be gone.
 * @property string|null $reporter_email Encrypted.
 * @property string|null $reporter_name Encrypted.
 * @property string|null $description Encrypted. Untrusted text.
 * @property array<string, mixed>|null $evidence
 * @property int $occurrences
 * @property CarbonImmutable $first_seen_at
 * @property CarbonImmutable $last_seen_at
 * @property int|null $assigned_to
 * @property int|null $appellant_id Who sent the appeal; null for a report, and once that account is gone.
 * @property AppealDecision|null $appeal_decision Null for a report, and while the appeal is open.
 * @property string|null $resolution Encrypted. For admins only; for an appeal, the answer the project's people read.
 * @property int|null $resolved_by
 * @property CarbonImmutable|null $resolved_at Set exactly while the report is closed.
 * @property string|null $duplicate_of
 * @property int|null $project_control_request_id The last suspension of the matched project made from this report; for an appeal, the suspension it is against.
 * @property string|null $submission_key
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'reference',
    'source',
    'category',
    'status',
    'severity',
    'target_url',
    'target_host',
    'project_id',
    'workspace_id',
    'reporter_email',
    'reporter_name',
    'description',
    'evidence',
    'occurrences',
    'first_seen_at',
    'last_seen_at',
    'assigned_to',
    'resolution',
    'resolved_by',
    'resolved_at',
    'duplicate_of',
    'project_control_request_id',
    'submission_key',
    'appellant_id',
    'appeal_decision',
])]
class AbuseReport extends Model
{
    /** @use HasFactory<AbuseReportFactory> */
    use HasFactory, HasUuids;

    /** Never serialized by accident; the admin detail names them on purpose. */
    protected $hidden = ['reporter_email', 'reporter_name', 'submission_key'];

    /** The column default, so a report not read back from the database has it too. */
    protected $attributes = ['occurrences' => 1];

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** @return BelongsTo<User, $this> */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /** @return BelongsTo<self, $this> */
    public function original(): BelongsTo
    {
        return $this->belongsTo(self::class, 'duplicate_of');
    }

    /** @return BelongsTo<User, $this> */
    public function appellant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'appellant_id');
    }

    /** @return BelongsTo<ProjectControlRequest, $this> */
    public function suspension(): BelongsTo
    {
        return $this->belongsTo(ProjectControlRequest::class, 'project_control_request_id');
    }

    /** @return HasMany<AbuseReportEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(AbuseReportEvent::class);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', AbuseReportStatus::open());
    }

    /**
     * Reports nobody has looked at that maintainers are told about at once:
     * phishing and malware, whatever a detector found, and appeals.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeUrgentAndNew(Builder $query): Builder
    {
        return $query
            ->where('status', AbuseReportStatus::New)
            ->where(fn (Builder $query): Builder => $query
                ->whereIn('category', AbuseReportCategory::urgent())
                ->orWhereIn('source', [...AbuseReportSource::detectors(), AbuseReportSource::Appeal]));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'source' => AbuseReportSource::class,
            'category' => AbuseReportCategory::class,
            'status' => AbuseReportStatus::class,
            'severity' => AbuseReportSeverity::class,
            'appeal_decision' => AppealDecision::class,
            'reporter_email' => 'encrypted',
            'reporter_name' => 'encrypted',
            // What people typed may say who they are, and a failed query puts its values in the log.
            'target_url' => 'encrypted',
            'description' => 'encrypted',
            'resolution' => 'encrypted',
            'evidence' => 'array',
            'occurrences' => 'integer',
            'first_seen_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
