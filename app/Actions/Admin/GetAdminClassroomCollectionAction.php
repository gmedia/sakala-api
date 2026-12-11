<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Data\Admin\AdminClassroomFilterData;
use App\Models\Classroom;
use App\Support\Admin\AdminClassroomDetails;
use App\Support\Admin\AdminSearch;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/** Classes of every host, newest first, for admins (ADR-026, slice A6). No participant is listed. */
final class GetAdminClassroomCollectionAction
{
    /** @return LengthAwarePaginator<int, Classroom> */
    public function handle(AdminClassroomFilterData $data): LengthAwarePaginator
    {
        $query = AdminClassroomDetails::apply(Classroom::query());

        AdminSearch::apply($query, ['name'], $data->search);

        return $query
            ->when($data->status !== null, fn ($query) => $query->where('status', $data->status))
            ->when($data->hostWorkspaceId !== null, fn ($query) => $query->where('host_workspace_id', $data->hostWorkspaceId))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(perPage: $data->perPage, page: $data->page)
            ->withQueryString();
    }
}
