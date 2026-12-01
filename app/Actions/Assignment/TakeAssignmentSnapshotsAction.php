<?php

declare(strict_types=1);

namespace App\Actions\Assignment;

use App\Enums\ClassroomStatus;
use App\Models\Assignment;
use App\Models\AssignmentSnapshot;
use App\Models\Classroom;
use App\Models\Workspace;
use App\Services\Learn\AssignmentProgress;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Takes the deadline snapshot of every assignment whose `due_at` has passed
 * and has none for that deadline yet (ADR-026, design sections 4 and 13): the
 * counts of AssignmentSummaryResource at that moment, from the same derived
 * statuses (AssignmentProgress), with no participant in it. Below
 * AssignmentSnapshot::MIN_PARTICIPANTS active participants only the count is
 * stored and the snapshot is `suppressed`: the per-status counts, failure
 * categories, submitted, and late are never written.
 *
 * Idempotent: the unique index on (assignment_id, due_at) and INSERT ... ON
 * CONFLICT DO NOTHING make a repeated or overlapping run insert nothing twice.
 * A deadline moved later after its snapshot gets a second row at the new
 * `due_at`; the first one stays as what was true at the first deadline.
 *
 * The counts are read without a lock (they are a moment's picture anyway).
 * The insert then takes FOR KEY SHARE on the host, the class, and the
 * assignment, in the order every class path keeps (`workspaces`, then
 * `classrooms`, then their rows), before the foreign keys would take the same
 * locks in an order of their own. Deleting the class or the assignment, which
 * locks host then class FOR UPDATE, therefore either finishes first (the
 * snapshot is skipped) or waits for the insert (and then nulls its links).
 */
final class TakeAssignmentSnapshotsAction
{
    /** Assignments per run; the command runs every minute, so a backlog clears quickly. */
    public const BATCH_SIZE = 100;

    /** PostgreSQL row lock that only conflicts with deleting the row or changing its key. Ignored on SQLite. */
    private const KEY_SHARE = 'for key share';

    public function __construct(
        private readonly AssignmentProgress $progress,
    ) {}

    /**
     * @param  string|null  $classroomId  Only that class's assignments, for a caller that is about to delete its
     *                                    submissions (the end-of-class purge).
     * @return int Snapshots inserted.
     */
    public function handle(?string $classroomId = null): int
    {
        $now = CarbonImmutable::now();
        $taken = 0;

        $due = Assignment::query()
            ->where('due_at', '<=', $now)
            ->when($classroomId !== null, fn ($query) => $query->where('classroom_id', $classroomId))
            // A purged class has no participant data left to count.
            ->whereHas('classroom', fn ($classroom) => $classroom->where('status', '!=', ClassroomStatus::Purged))
            ->whereNotExists(fn (QueryBuilder $snapshot) => $snapshot
                ->from('assignment_snapshots')
                ->whereColumn('assignment_snapshots.assignment_id', 'assignments.id')
                ->whereColumn('assignment_snapshots.due_at', 'assignments.due_at'))
            ->with('classroom:id,host_workspace_id,name,status')
            ->orderBy('due_at')
            ->orderBy('id')
            ->limit(self::BATCH_SIZE)
            ->get();

        foreach ($due as $assignment) {
            $taken += $this->snapshot($assignment, $now) ? 1 : 0;
        }

        return $taken;
    }

    private function snapshot(Assignment $assignment, CarbonImmutable $now): bool
    {
        $summary = $this->progress->summarize($assignment, $this->progress->participantsOf($assignment));
        $categories = [];

        foreach ($summary->failureCategories as $entry) {
            $categories[$entry['category']->value] = $entry['count'];
        }

        // The stored value, so the unique index and the sweep's NOT EXISTS compare like with like.
        $dueAt = $assignment->getRawOriginal('due_at');

        return DB::transaction(function () use ($assignment, $summary, $categories, $dueAt, $now): bool {
            $classroom = $assignment->classroom;

            if ($classroom === null) {
                return false;
            }

            Workspace::query()->whereKey($classroom->host_workspace_id)->lock(self::KEY_SHARE)->first(['id']);

            /** @var Classroom|null $lockedClassroom */
            $lockedClassroom = Classroom::query()->whereKey($classroom->id)->lock(self::KEY_SHARE)->first(['id', 'host_workspace_id', 'name', 'status']);
            $lockedAssignment = Assignment::query()->whereKey($assignment->id)->lock(self::KEY_SHARE)->first(['id', 'title']);

            if ($lockedClassroom === null || $lockedAssignment === null || $lockedClassroom->status === ClassroomStatus::Purged) {
                return false;
            }

            $model = new AssignmentSnapshot;
            $suppressed = AssignmentSnapshot::suppresses($summary->participants);

            return DB::table('assignment_snapshots')->insertOrIgnore([
                'id' => (string) Str::uuid7(),
                'assignment_id' => $lockedAssignment->id,
                'classroom_id' => $lockedClassroom->id,
                'host_workspace_id' => $lockedClassroom->host_workspace_id,
                'classroom_name' => $lockedClassroom->name,
                'assignment_title' => $lockedAssignment->title,
                'due_at' => $dueAt,
                'taken_at' => $model->fromDateTime($now),
                'participants_count' => $summary->participants,
                'suppressed' => $suppressed,
                'status_counts' => $suppressed ? null : json_encode($summary->statusCounts, JSON_THROW_ON_ERROR),
                'failure_categories' => $suppressed ? null : json_encode((object) $categories, JSON_THROW_ON_ERROR),
                'submitted_count' => $suppressed ? null : $summary->submitted,
                'late_count' => $suppressed ? null : $summary->late,
            ]) === 1;
        }, 3);
    }
}
