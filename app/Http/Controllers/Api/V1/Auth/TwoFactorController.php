<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Actions\Auth\ConfirmTwoFactorAction;
use App\Actions\Auth\DisableTwoFactorAction;
use App\Actions\Auth\EnableTwoFactorAction;
use App\Actions\Auth\GetTwoFactorStatusAction;
use App\Actions\Auth\LogoutCurrentUserAction;
use App\Actions\Auth\RegenerateRecoveryCodesAction;
use App\Exceptions\TwoFactor\RecentAuthenticationRequiredException;
use App\Exceptions\TwoFactor\TwoFactorAlreadyEnabledException;
use App\Exceptions\TwoFactor\TwoFactorCodeInvalidException;
use App\Exceptions\TwoFactor\TwoFactorDisableRefusedException;
use App\Exceptions\TwoFactor\TwoFactorEnrolmentExpiredException;
use App\Exceptions\TwoFactor\TwoFactorNotEnabledException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\ConfirmTwoFactorRequest;
use App\Http\Resources\Api\V1\Auth\RecoveryCodesResource;
use App\Http\Resources\Api\V1\Auth\TwoFactorEnrolmentResource;
use App\Http\Resources\Api\V1\Auth\TwoFactorStatusResource;
use App\Models\User;
use App\Services\Auth\RecentAuthentication;
use App\Services\Auth\SessionGeneration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Two-factor authentication of the signed-in account (docs/AUTHENTICATION.md). */
final class TwoFactorController extends Controller
{
    public function __construct(
        private readonly RecentAuthentication $recentAuthentication,
    ) {}

    /** Whether the account may enrol, whether it has, and how many recovery codes are left. */
    public function show(Request $request, GetTwoFactorStatusAction $action): TwoFactorStatusResource
    {
        /** @var User $user */
        $user = $request->user();

        return TwoFactorStatusResource::make($action->handle($user));
    }

    /**
     * Start enrolment: a new secret to add to an authenticator app.
     *
     * Nothing changes at login until the secret is confirmed. Calling it again replaces an unconfirmed secret.
     * Needs a recent login or confirmation. `404` while enrolment is not available.
     *
     * @scramble-return TwoFactorEnrolmentResource
     *
     * @throws RecentAuthenticationRequiredException
     * @throws TwoFactorAlreadyEnabledException
     */
    public function store(Request $request, EnableTwoFactorAction $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->recentAuthentication->ensure($request->session(), $user);

        return TwoFactorEnrolmentResource::make($action->handle($user))
            ->response()
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Turn two-factor authentication on with the first code of the new secret.
     *
     * Answers the recovery codes, this once. Every other session of the account ends; API tokens keep working.
     *
     * @scramble-return RecoveryCodesResource
     *
     * @throws TwoFactorAlreadyEnabledException
     * @throws TwoFactorEnrolmentExpiredException
     * @throws TwoFactorCodeInvalidException
     */
    public function confirm(ConfirmTwoFactorRequest $request, ConfirmTwoFactorAction $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $codes = $action->handle($user, $request->code());

        // This session proved both factors: it goes on, under a new ID.
        $request->session()->regenerate(destroy: true);
        SessionGeneration::stamp($request->session(), $user);
        $this->recentAuthentication->mark($request->session());

        return $this->recoveryCodes($codes);
    }

    /**
     * Replace the recovery codes. The earlier ones stop working at once.
     *
     * Needs a recent login or confirmation. Answers the new codes, this once.
     *
     * @scramble-return RecoveryCodesResource
     *
     * @throws RecentAuthenticationRequiredException
     * @throws TwoFactorNotEnabledException
     */
    public function regenerateRecoveryCodes(Request $request, RegenerateRecoveryCodesAction $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->recentAuthentication->ensure($request->session(), $user);

        return $this->recoveryCodes($action->handle($user));
    }

    /**
     * Turn two-factor authentication off.
     *
     * Ends every session of the account, this one included, and revokes all of its API tokens: sign in again
     * afterwards. Needs a recent login or confirmation. Refused for an account that must have it (`required`).
     *
     * @throws RecentAuthenticationRequiredException
     * @throws TwoFactorDisableRefusedException
     * @throws TwoFactorNotEnabledException
     */
    public function destroy(Request $request, DisableTwoFactorAction $action, LogoutCurrentUserAction $logout): Response
    {
        /** @var User $user */
        $user = $request->user();
        $this->recentAuthentication->ensure($request->session(), $user);

        $action->handle($user);
        $logout->handle($request->session());

        return response()->noContent();
    }

    /** @param  list<string>  $codes */
    private function recoveryCodes(array $codes): JsonResponse
    {
        return RecoveryCodesResource::make($codes)
            ->response()
            ->header('Cache-Control', 'no-store');
    }
}
