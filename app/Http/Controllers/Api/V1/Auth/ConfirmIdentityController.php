<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Actions\Auth\ConfirmIdentityAction;
use App\Exceptions\TwoFactor\RecentAuthenticationRequiredException;
use App\Exceptions\TwoFactor\TwoFactorCodeInvalidException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\ConfirmIdentityRequest;
use App\Http\Resources\Api\V1\Auth\RecentAuthenticationResource;
use App\Models\User;

final class ConfirmIdentityController extends Controller
{
    /**
     * Confirm again that the owner is at this session, before a sensitive step.
     *
     * An account with two-factor authentication sends `code` or `recovery_code`, any other its `password`. Sending
     * the wrong kind answers `403 REAUTHENTICATION_REQUIRED` with the `methods` this account can use.
     *
     * @throws RecentAuthenticationRequiredException
     * @throws TwoFactorCodeInvalidException
     */
    public function __invoke(ConfirmIdentityRequest $request, ConfirmIdentityAction $action): RecentAuthenticationResource
    {
        /** @var User $user */
        $user = $request->user();

        return RecentAuthenticationResource::make(
            $action->handle($request->session(), $user, $request->toProof(), $request->password()),
        );
    }
}
