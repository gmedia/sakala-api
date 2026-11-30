<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Actions\Institution\ConfirmCampusVerificationAction;
use App\Actions\Institution\GetCampusVerificationStatusAction;
use App\Actions\Institution\ReleaseCampusVerificationAction;
use App\Actions\Institution\RequestCampusVerificationAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\ConfirmInstitutionVerificationRequest;
use App\Http\Requests\Api\V1\Auth\RequestInstitutionVerificationRequest;
use App\Http\Resources\Api\V1\Auth\InstitutionVerificationStatusResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Campus email verification of the signed-in account (ADR-025). There is no
 * ID in the path: every endpoint works on the session's own account. `404`
 * while `SAKALA_CAMPUS_VERIFICATION_ENABLED` is off.
 */
final class InstitutionVerificationController extends Controller
{
    /** The account's campus verification and whether its profile applies to the personal workspace. */
    public function show(Request $request, GetCampusVerificationStatusAction $status): InstitutionVerificationStatusResource
    {
        /** @var User $user */
        $user = $request->user();

        return new InstitutionVerificationStatusResource($status->handle($user));
    }

    /**
     * Send a 6-digit code to a campus address. The code is valid 30 minutes and replaces any earlier one.
     *
     * Answers `202` with the status, the same whether or not the address is verified on another account (that address
     * gets a notice instead of a code, so confirming it fails). `422 CAMPUS_EMAIL_NOT_ELIGIBLE`,
     * `CAMPUS_EMAIL_DOMAIN_BLOCKED`, or `CAMPUS_VERIFICATION_FULL`, `429 CAMPUS_VERIFICATION_RATE_LIMITED`, and
     * `503 EMAIL_DELIVERY_UNAVAILABLE` or `CAMPUS_VERIFICATION_UNAVAILABLE` are answered before anything is sent.
     *
     * @status 202
     */
    public function store(
        RequestInstitutionVerificationRequest $request,
        RequestCampusVerificationAction $action,
        GetCampusVerificationStatusAction $status,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        $action->handle($user, $request->email());

        return (new InstitutionVerificationStatusResource($status->handle($user)))
            ->response()
            ->setStatusCode(202);
    }

    /**
     * Confirm the pending code. On success the claim is `verified` for 12 months and the "Kampus terverifikasi"
     * profile applies to the personal workspace, unless an admin's profile is attached. A previous active claim ends
     * as replaced. Sending the same right code again answers the same status.
     *
     * `422 CAMPUS_VERIFICATION_CODE_INVALID` for a wrong, expired, or spent code (5 attempts per code), `409
     * CAMPUS_EMAIL_TAKEN` when another account confirmed the address first, `422 CAMPUS_VERIFICATION_FULL` when the
     * last place was taken meanwhile.
     */
    public function confirm(
        ConfirmInstitutionVerificationRequest $request,
        ConfirmCampusVerificationAction $action,
        GetCampusVerificationStatusAction $status,
    ): InstitutionVerificationStatusResource {
        /** @var User $user */
        $user = $request->user();

        $action->handle($user, $request->code());

        return new InstitutionVerificationStatusResource($status->handle($user));
    }

    /**
     * Release the verification. A verified claim enters its 30-day grace at once (the profile still applies, the
     * address stays held); a pending code is discarded. Releasing again changes nothing.
     */
    public function destroy(Request $request, ReleaseCampusVerificationAction $action, GetCampusVerificationStatusAction $status): InstitutionVerificationStatusResource
    {
        /** @var User $user */
        $user = $request->user();

        $action->handle($user);

        return new InstitutionVerificationStatusResource($status->handle($user));
    }
}
