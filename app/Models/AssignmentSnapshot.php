<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AssignmentParticipantStatus;
use App\Enums\DeploymentFailureCategory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How a class stood on an assignment once its deadline passed (ADR-026,
 * design sections 4 and 13): counts only, the pilot's metric. No enrollment,
 * account, student number, or name is stored, and every link is nulled when
 * what it points to is deleted, so a snapshot outlives the class.
 *
 * @property string $id
 * @property string|null $assignment_id Null once the assignment is deleted.
 * @property string|null $classroom_id Null once the class is deleted.
 * @property string|null $host_workspace_id Null once the host team is deleted.
 * @property string $classroom_name The class name when the snapshot was taken.
 * @property string $assignment_title The assignment title when the snapshot was taken.
 * @property CarbonImmutable $due_at The deadline the snapshot belongs to.
 * @property CarbonImmutable $taken_at When the sweep counted, shortly after `due_at`.
 * @property int $participants_count Active participants of the class.
 * @property bool $suppressed Fewer than MIN_PARTICIPANTS: the four fields below were never stored.
 * @property array<string, int>|null $status_counts AssignmentParticipantStatus value => participants; null when suppressed.
 * @property array<string, int>|null $failure_categories DeploymentFailureCategory value => participants in `failed`; null when suppressed.
 * @property int|null $submitted_count Null when suppressed.
 * @property int|null $late_count Null when suppressed.
 */
#[Fillable(['assignment_id', 'classroom_id', 'host_workspace_id', 'classroom_name', 'assignment_title', 'due_at', 'taken_at', 'participants_count', 'suppressed', 'status_counts', 'failure_categories', 'submitted_count', 'late_count'])]
class AssignmentSnapshot extends Model
{
    use HasUuids;

    /**
     * Below this many active participants a snapshot keeps the participant
     * count only (k-anonymity, k = 5). In a small class each count points at
     * a person: one participant and "1 failed" is that person's result, and
     * the `classroom.joined` audit event names who joined. The pilot metric
     * loses nothing it needs, since a class that small says little about a
     * share of healthy apps. Not a setting: lowering it would turn the
     * snapshot into per-person data that privacy notice section 9 does not
     * cover.
     */
    public const MIN_PARTICIPANTS = 5;

    /** Whether a class of $participants is too small for its counts to be stored. */
    public static function suppresses(int $participants): bool
    {
        return $participants < self::MIN_PARTICIPANTS;
    }

    /** Taken once and never changed; `taken_at` is its time. */
    public $timestamps = false;

    /**
     * Participants in $status; 0 for a status the enum gained after the snapshot was taken. Only for a snapshot that
     * is not suppressed.
     */
    public function count(AssignmentParticipantStatus $status): int
    {
        return (int) ($this->status_counts[$status->value] ?? 0);
    }

    /**
     * Failure categories somebody hit, most frequent first, ties in the enum's
     * order, like AssignmentSummaryResource.
     *
     * @return list<array{category: DeploymentFailureCategory, count: int}>
     */
    public function failureCategoryList(): array
    {
        return self::sortedCategories($this->failure_categories ?? []);
    }

    /**
     * @param  array<string, int>  $counts  DeploymentFailureCategory value => participants
     * @return list<array{category: DeploymentFailureCategory, count: int}>
     */
    public static function sortedCategories(array $counts): array
    {
        $list = [];

        foreach (DeploymentFailureCategory::cases() as $category) {
            $count = (int) ($counts[$category->value] ?? 0);

            if ($count > 0) {
                $list[] = ['category' => $category, 'count' => $count];
            }
        }

        usort($list, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return $list;
    }

    /** @return BelongsTo<Assignment, $this> */
    public function assignment(): BelongsTo
    {
        return $this->belongsTo(Assignment::class);
    }

    /** @return BelongsTo<Classroom, $this> */
    public function classroom(): BelongsTo
    {
        return $this->belongsTo(Classroom::class);
    }

    /** @return BelongsTo<Workspace, $this> */
    public function host(): BelongsTo
    {
        return $this->belongsTo(Workspace::class, 'host_workspace_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'due_at' => 'immutable_datetime',
            'taken_at' => 'immutable_datetime',
            'participants_count' => 'integer',
            'suppressed' => 'boolean',
            'status_counts' => 'array',
            'failure_categories' => 'array',
            'submitted_count' => 'integer',
            'late_count' => 'integer',
        ];
    }
}
