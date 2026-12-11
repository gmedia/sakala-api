<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresDatesInUtc;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What a class asks its participants to deploy (ADR-026, slice A3). Holds no
 * grade, score, or grading comment, and neither does anything under it.
 *
 * @property string $id
 * @property string $classroom_id
 * @property string $title
 * @property string|null $description Plain text, shown as text, never as HTML.
 * @property string|null $template_repository `owner/repo` on GitHub.
 * @property string $check_path Validated by AssignmentCheckPath; the host always comes from the project.
 * @property CarbonImmutable $due_at
 * @property bool $allows_late
 * @property int $position
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['classroom_id', 'title', 'description', 'template_repository', 'check_path', 'due_at', 'allows_late', 'position'])]
class Assignment extends Model
{
    use HasUuids, StoresDatesInUtc;

    /** GitHub's "Use this template" page, where a participant makes their own repository from the template. */
    public function templateGenerateUrl(): ?string
    {
        return $this->template_repository === null ? null : "https://github.com/{$this->template_repository}/generate";
    }

    public function templateUrl(): ?string
    {
        return $this->template_repository === null ? null : "https://github.com/{$this->template_repository}";
    }

    /** @return BelongsTo<Classroom, $this> */
    public function classroom(): BelongsTo
    {
        return $this->belongsTo(Classroom::class);
    }

    /** @return HasMany<AssignmentSubmission, $this> */
    public function submissions(): HasMany
    {
        return $this->hasMany(AssignmentSubmission::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'due_at' => 'immutable_datetime',
            'allows_late' => 'boolean',
            'position' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
