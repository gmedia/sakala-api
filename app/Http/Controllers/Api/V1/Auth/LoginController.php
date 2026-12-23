<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Actions\Auth\GetCurrentUserAction;
use App\Actions\Auth\LoginAction;
use App\Data\Auth\PendingTwoFactorLoginData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\LoginRequest;
use App\Http\Resources\Api\V1\Auth\TwoFactorChallengeResource;
use App\Http\Resources\Api\V1\Auth\UserResource;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Http\JsonResponse;

final class LoginController extends Controller
{
    /** `202` means the password was right and the account needs a second factor; nobody is signed in yet. */
    #[OpenApiResponse(200, 'Signed in.', type: 'array{data: UserResource}')]
    #[OpenApiResponse(202, 'The login waits for a second factor (`POST /api/v1/auth/two-factor-challenge`).', type: 'array{data: TwoFactorChallengeResource}')]
    public function __invoke(
        LoginRequest $request,
        LoginAction $login,
        GetCurrentUserAction $getCurrentUser,
    ): JsonResponse {
        $result = $login->handle($request->toData());

        if ($result instanceof PendingTwoFactorLoginData) {
            return TwoFactorChallengeResource::make($result)
                ->response()
                ->setStatusCode(JsonResponse::HTTP_ACCEPTED);
        }

        $request->session()->regenerate();

        return UserResource::make($getCurrentUser->handle($result))->response();
    }
}
