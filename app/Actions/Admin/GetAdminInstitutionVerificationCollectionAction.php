<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Data\Admin\AdminInstitutionVerificationFilterData;
use App\Enums\InstitutionVerificationStatus;
use App\Models\InstitutionVerification;
use App\Services\Institution\CampusVerificationPolicy;
use App\Support\Admin\AdminSearch;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/** Campus verification claims of every account, newest first (ADR-025). */
final class GetAdminInstitutionVerificationCollectionAction
{
    /** @return LengthAwarePaginator<int, InstitutionVerification> */
    public function handle(AdminInstitutionVerificationFilterData $data): LengthAwarePaginator
    {
        $query = InstitutionVerification::query()->with('user:id,name,username');

        AdminSearch::apply($query, ['email', 'institution_domain'], $data->search === null ? null : strtolower($data->search));

        $staleBefore = CarbonImmutable::now()->subDays(CampusVerificationPolicy::STALE_REVIEW_DAYS);
        $ended = [InstitutionVerificationStatus::Expired->value, InstitutionVerificationStatus::Revoked->value];

        return $query
            ->when($data->status !== null, fn ($query) => $query->where('status', $data->status))
            ->when($data->domain !== null, fn ($query) => $query->where('institution_domain', $data->domain))
            ->when($data->userId !== null, fn ($query) => $query->where('user_id', $data->userId))
            ->when($data->stale === true, fn ($query) => $query->whereIn('status', $ended)->where('ended_at', '<=', $staleBefore))
            ->when($data->stale === false, fn ($query) => $query->where(fn ($query) => $query->whereNotIn('status', $ended)->orWhere('ended_at', '>', $staleBefore)))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(perPage: $data->perPage, page: $data->page)
            ->withQueryString();
    }
}
