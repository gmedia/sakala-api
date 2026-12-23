<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Actions\Auth\CompleteTwoFactorChallengeAction;
use App\Actions\Auth\GetCurrentUserAction;
use App\Exceptions\TwoFactor\TwoFactorChallengeExpiredException;
use App\Exceptions\TwoFactor\TwoFactorCodeInvalidException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\TwoFactorChallengeRequest;
use App\Http\Resources\Api\V1\Auth\TwoFactorChallengeResource;
use App\Http\Resources\Api\V1\Auth\UserResource;
use App\Services\Auth\PendingTwoFactorLogin;
use Illuminate\Http\Request;

/** The second step of a login, for a session that passed the first and is not signed in yet. */
final class TwoFactorChallengeController extends Controller
{
    /**
     * Show the login that waits for its second factor on this session.
     *
     * For the page a GitHub or Google login lands on, and after a reload.
     *
     * @throws TwoFactorChallengeExpiredException
     */
    public function show(Request $request, PendingTwoFactorLogin $pendingLogin): TwoFactorChallengeResource
    {
        return TwoFactorChallengeResource::make(
            $pendingLogin->find($request->session()) ?? throw new TwoFactorChallengeExpiredException,
        );
    }

    /**
     * Finish the login with an authenticator code or a recovery code.
     *
     * Send `code` or `recovery_code`, not both. Each works once.
     *
     * @scramble-return UserResource
     *
     * @throws TwoFactorChallengeExpiredException
     * @throws TwoFactorCodeInvalidException
     */
    public function store(
        TwoFactorChallengeRequest $request,
        CompleteTwoFactorChallengeAction $action,
        GetCurrentUserAction $getCurrentUser,
    ): UserResource {
        $user = $action->handle($request->session(), $request->toProof());

        return UserResource::make($getCurrentUser->handle($user));
    }
}
