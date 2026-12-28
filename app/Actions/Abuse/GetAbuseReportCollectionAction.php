<?php

declare(strict_types=1);

namespace App\Actions\Abuse;

use App\Data\Abuse\AbuseReportFilterData;
use App\Enums\AbuseReportStatus;
use App\Models\AbuseReport;
use App\Support\Admin\AdminSearch;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/** Abuse reports for admins, newest first. */
final class GetAbuseReportCollectionAction
{
    /** @return LengthAwarePaginator<int, AbuseReport> */
    public function handle(AbuseReportFilterData $data): LengthAwarePaginator
    {
        $query = AbuseReport::query()->with(['project:id,name,slug,status', 'assignee:id,name']);

        AdminSearch::apply($query, ['reference', 'target_host'], $data->search);

        return $query
            ->when($data->status !== null, fn ($query) => $query->where('status', $data->status))
            ->when($data->open === true, fn ($query) => $query->whereIn('status', AbuseReportStatus::open()))
            ->when($data->open === false, fn ($query) => $query->whereNotIn('status', AbuseReportStatus::open()))
            ->when($data->source !== null, fn ($query) => $query->where('source', $data->source))
            ->when($data->category !== null, fn ($query) => $query->where('category', $data->category))
            ->when($data->matched === true, fn ($query) => $query->whereNotNull('project_id'))
            ->when($data->matched === false, fn ($query) => $query->whereNull('project_id'))
            ->when($data->projectId !== null, fn ($query) => $query->where('project_id', $data->projectId))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(perPage: $data->perPage, page: $data->page)
            ->withQueryString();
    }
}
