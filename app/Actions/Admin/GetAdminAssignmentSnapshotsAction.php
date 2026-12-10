<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Data\Admin\AdminAssignmentSnapshotFilterData;
use App\Data\Admin\AdminAssignmentSnapshotTotalsData;
use App\Enums\AssignmentParticipantStatus;
use App\Models\AssignmentSnapshot;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Deadline snapshots across every class, for admins (ADR-026, slice A6):
 * the list, newest deadline first, and the totals the pilot report reads.
 */
final class GetAdminAssignmentSnapshotsAction
{
    /** @return LengthAwarePaginator<int, AssignmentSnapshot> */
    public function page(AdminAssignmentSnapshotFilterData $data): LengthAwarePaginator
    {
        return $this->filtered($data)
            ->orderByDesc('due_at')
            ->orderByDesc('id')
            ->paginate(perPage: $data->perPage, page: $data->page)
            ->withQueryString();
    }

    /**
     * Sums over every snapshot the filters match that is not suppressed (a
     * class under AssignmentSnapshot::MIN_PARTICIPANTS stored no counts to
     * add); the suppressed ones are only counted. The counts are JSON per
     * snapshot, so they are added up here, a chunk at a time; a pilot holds a
     * few hundred snapshots at most.
     */
    public function totals(AdminAssignmentSnapshotFilterData $data): AdminAssignmentSnapshotTotalsData
    {
        $statusCounts = array_fill_keys(array_column(AssignmentParticipantStatus::cases(), 'value'), 0);
        $categories = [];
        $snapshots = 0;
        $suppressed = 0;
        $participants = 0;
        $submitted = 0;
        $late = 0;
        $classrooms = [];

        foreach ($this->filtered($data)->orderBy('id')->lazyById() as $snapshot) {
            if ($snapshot->suppressed) {
                $suppressed++;

                continue;
            }

            $snapshots++;
            $participants += $snapshot->participants_count;
            $submitted += (int) $snapshot->submitted_count;
            $late += (int) $snapshot->late_count;

            if ($snapshot->classroom_id !== null) {
                $classrooms[$snapshot->classroom_id] = true;
            }

            foreach (AssignmentParticipantStatus::cases() as $status) {
                $statusCounts[$status->value] += $snapshot->count($status);
            }

            foreach ($snapshot->failure_categories ?? [] as $category => $count) {
                $categories[$category] = ($categories[$category] ?? 0) + (int) $count;
            }
        }

        return new AdminAssignmentSnapshotTotalsData(
            snapshots: $snapshots,
            suppressedSnapshots: $suppressed,
            classrooms: count($classrooms),
            participants: $participants,
            statusCounts: $statusCounts,
            failureCategories: AssignmentSnapshot::sortedCategories($categories),
            submitted: $submitted,
            late: $late,
        );
    }

    /** @return Builder<AssignmentSnapshot> */
    private function filtered(AdminAssignmentSnapshotFilterData $data): Builder
    {
        return AssignmentSnapshot::query()
            ->when($data->classroomId !== null, fn ($query) => $query->where('classroom_id', $data->classroomId))
            ->when($data->hostWorkspaceId !== null, fn ($query) => $query->where('host_workspace_id', $data->hostWorkspaceId));
    }
}
