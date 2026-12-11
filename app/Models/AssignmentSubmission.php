<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A participant's work on one assignment (ADR-026): the project they linked
 * and, once they press "Kumpulkan", what was submitted. One row per
 * assignment per enrollment, and a project on one row at most (unique
 * indexes). Submitting again overwrites the row; the audit trail keeps each
 * submission.
 *
 * @property string $id
 * @property string $assignment_id
 * @property string $enrollment_id
 * @property string|null $project_id Null before linking, and once the project is purged.
 * @property CarbonImmutable|null $submitted_at When "Kumpulkan" was pressed.
 * @property string|null $submitted_deployment_id The deployment recorded then: one still queued or building, else the active one.
 * @property string|null $submitted_commit_sha
 * @property bool|null $late Whether `submitted_at` was after `due_at`; null before submitting.
 * @property CarbonImmutable|null $project_moved_at When the participant moved the linked project to their personal workspace, which released the link.
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['assignment_id', 'enrollment_id', 'project_id', 'submitted_at', 'submitted_deployment_id', 'submitted_commit_sha', 'late', 'project_moved_at'])]
class AssignmentSubmission extends Model
{
    use HasUuids;

    /** @return BelongsTo<Assignment, $this> */
    public function assignment(): BelongsTo
    {
        return $this->belongsTo(Assignment::class);
    }

    /** @return BelongsTo<ClassroomEnrollment, $this> */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(ClassroomEnrollment::class);
    }

    /**
     * The linked project. A deleted (trashed) project is left out, so the
     * participant shows as not started and may link another one.
     *
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<Deployment, $this> */
    public function submittedDeployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class, 'submitted_deployment_id');
    }

    /** @return HasMany<AssignmentCheck, $this> */
    public function checks(): HasMany
    {
        return $this->hasMany(AssignmentCheck::class, 'submission_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'submitted_at' => 'immutable_datetime',
            'late' => 'boolean',
            'project_moved_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
