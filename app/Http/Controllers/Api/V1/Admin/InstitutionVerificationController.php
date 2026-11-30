<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Admin\GetAdminInstitutionVerificationCollectionAction;
use App\Actions\Institution\AllowCampusReclaimAction;
use App\Actions\Institution\RevokeCampusVerificationAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\AdminReasonRequest;
use App\Http\Requests\Api\V1\Admin\IndexAdminInstitutionVerificationRequest;
use App\Http\Resources\Api\V1\Admin\AdminInstitutionVerificationResource;
use App\Models\InstitutionVerification;
use App\Models\User;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Campus verification claims across accounts, for admins (ADR-025). `404`
 * while `SAKALA_CAMPUS_VERIFICATION_ENABLED` is off.
 */
final class InstitutionVerificationController extends Controller
{
    /** Claims of every account, newest first, with filters. */
    public function index(IndexAdminInstitutionVerificationRequest $request, GetAdminInstitutionVerificationCollectionAction $action): AnonymousResourceCollection
    {
        return AdminInstitutionVerificationResource::collection($action->handle($request->toData()));
    }

    /**
     * Revoke a pending, verified, or grace claim for abuse, without grace. The campus profile is released when a
     * verification attached it, the databases lock when they no longer fit (nothing is deleted), and the user is
     * told the reason. The account's other pending code is discarded, and the account cannot claim the same address
     * again until an admin allows it (`blocks_reclaim`). `409 INSTITUTION_VERIFICATION_NOT_ACTIVE` for a claim that
     * already ended.
     */
    public function revoke(AdminReasonRequest $request, InstitutionVerification $verification, RevokeCampusVerificationAction $action): AdminInstitutionVerificationResource
    {
        /** @var User $admin */
        $admin = $request->user();

        return new AdminInstitutionVerificationResource($action->handle($admin, $verification, $request->reason())->load('user:id,name,username'));
    }

    /**
     * Let the account of a revoked claim verify the same address again. The claim stays `revoked`.
     * `409 INSTITUTION_VERIFICATION_NOT_BLOCKING` when the claim does not hold the address (`blocks_reclaim` false).
     */
    public function allowReclaim(AdminReasonRequest $request, InstitutionVerification $verification, AllowCampusReclaimAction $action): AdminInstitutionVerificationResource
    {
        /** @var User $admin */
        $admin = $request->user();

        return new AdminInstitutionVerificationResource($action->handle($admin, $verification, $request->reason())->load('user:id,name,username'));
    }
}
