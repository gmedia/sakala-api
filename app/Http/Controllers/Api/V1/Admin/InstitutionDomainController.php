<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Institution\SaveInstitutionDomainAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\AdminPageRequest;
use App\Http\Requests\Api\V1\Admin\StoreInstitutionDomainRequest;
use App\Http\Requests\Api\V1\Admin\UpdateInstitutionDomainRequest;
use App\Http\Resources\Api\V1\Admin\InstitutionDomainResource;
use App\Models\InstitutionDomain;
use App\Models\User;
use App\Support\Admin\AdminSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Names and blocks of institution domains for campus verification
 * (ADR-025). `404` while `SAKALA_CAMPUS_VERIFICATION_ENABLED` is off.
 */
final class InstitutionDomainController extends Controller
{
    /** Institution domains by domain; `search` matches the domain or the name. */
    public function index(AdminPageRequest $request): AnonymousResourceCollection
    {
        $query = InstitutionDomain::query();

        AdminSearch::apply($query, ['domain', 'name'], $request->searchTerm());

        return InstitutionDomainResource::collection(
            $query->orderBy('domain')->orderBy('id')->paginate(perPage: $request->pageSize(), page: $request->pageNumber())->withQueryString(),
        );
    }

    /**
     * Name or block a domain. Answers `200` with the row: a domain that already has one is changed in place, so this
     * is safe to send again.
     */
    public function store(StoreInstitutionDomainRequest $request, SaveInstitutionDomainAction $action): JsonResponse
    {
        /** @var User $admin */
        $admin = $request->user();
        $domain = $action->handle($admin, null, $request->domain(), $request->changes(), $request->reason());

        return (new InstitutionDomainResource($domain))->response()->setStatusCode(200);
    }

    /** Change a domain's name or block. Fields left out stay as they are; unblocking clears the reason. */
    public function update(UpdateInstitutionDomainRequest $request, InstitutionDomain $institutionDomain, SaveInstitutionDomainAction $action): InstitutionDomainResource
    {
        /** @var User $admin */
        $admin = $request->user();

        return new InstitutionDomainResource($action->handle($admin, $institutionDomain, $institutionDomain->domain, $request->changes(), $request->reason()));
    }
}
