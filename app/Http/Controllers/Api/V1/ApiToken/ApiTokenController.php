<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\ApiToken;

use App\Actions\ApiToken\CreateApiTokenAction;
use App\Actions\ApiToken\GetApiTokenCollectionAction;
use App\Actions\ApiToken\RegenerateApiTokenAction;
use App\Actions\ApiToken\RevokeAllApiTokensAction;
use App\Actions\ApiToken\RevokeApiTokenAction;
use App\Data\ApiToken\NewApiTokenData;
use App\Exceptions\ApiToken\ApiTokenLimitExceededException;
use App\Exceptions\ApiToken\ApiTokenScopeNotAllowedException;
use App\Exceptions\TwoFactor\RecentAuthenticationRequiredException;
use App\Exceptions\TwoFactor\WorkspaceTwoFactorRequiredException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ApiToken\RegenerateApiTokenRequest;
use App\Http\Requests\Api\V1\ApiToken\StoreApiTokenRequest;
use App\Http\Resources\Api\V1\ApiToken\ApiTokenCollectionResource;
use App\Http\Resources\Api\V1\ApiToken\NewApiTokenResource;
use App\Models\User;
use App\Services\Auth\RecentAuthentication;
use App\Support\ApiToken\ApiTokenAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The signed-in account's personal access tokens (api #130), for the CLI, CI,
 * and AI agents. Console session only (`auth:web`): a token can never manage
 * tokens. Every endpoint answers `404` while `SAKALA_API_TOKENS_ENABLED` is
 * off. Only the owner sees or changes a token; another account's token
 * answers `404`. Creating and regenerating share a limit of 10 per hour per
 * account (`429` beyond).
 */
final class ApiTokenController extends Controller
{
    public function __construct(
        private readonly RecentAuthentication $recentAuthentication,
    ) {}

    /** The account's tokens, newest first, expired ones included until they are pruned 30 days after expiry. */
    public function index(Request $request, GetApiTokenCollectionAction $action): ApiTokenCollectionResource
    {
        return new ApiTokenCollectionResource($action->handle($this->user($request)));
    }

    /**
     * Create a token bound to one workspace. The response carries the plaintext once; it cannot be read again. The
     * account is told in-app, and by email while email delivery is on. An account with two-factor authentication needs a
     * recent login or confirmation.
     *
     * @throws RecentAuthenticationRequiredException
     * @throws WorkspaceTwoFactorRequiredException
     * @throws ApiTokenScopeNotAllowedException
     * @throws ApiTokenLimitExceededException
     */
    public function store(StoreApiTokenRequest $request, CreateApiTokenAction $action): JsonResponse
    {
        $user = $this->user($request);
        $this->recentAuthentication->ensureWithTwoFactor($request, $user);

        return $this->newToken($user, $action->handle($user, $request->toData()))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Give the token a new plaintext; the old one stops working at once. Name, scopes, and workspace stay, and the
     * expiry restarts from now. The response carries the new plaintext once. An account with two-factor authentication
     * needs a recent login or confirmation.
     *
     * @throws RecentAuthenticationRequiredException
     * @throws WorkspaceTwoFactorRequiredException
     * @throws ApiTokenLimitExceededException
     */
    public function regenerate(RegenerateApiTokenRequest $request, int $apiToken, RegenerateApiTokenAction $action): NewApiTokenResource
    {
        $user = $this->user($request);
        $this->recentAuthentication->ensureWithTwoFactor($request, $user);

        return $this->newToken($user, $action->handle($user, $apiToken, $request->expiresInDays()));
    }

    /** Revoke the token; whatever uses it is refused from the next request on. */
    public function destroy(Request $request, int $apiToken, RevokeApiTokenAction $action): Response
    {
        $action->handle($this->user($request), $apiToken);

        return response()->noContent();
    }

    /** Revoke every token of the account, in every workspace. */
    public function destroyAll(Request $request, RevokeAllApiTokensAction $action): Response
    {
        $user = $this->user($request);
        $action->handle($user, ApiTokenAudit::REASON_USER, $user);

        return response()->noContent();
    }

    private function newToken(User $user, NewApiTokenData $created): NewApiTokenResource
    {
        $workspace = $created->token->workspace;

        return (new NewApiTokenResource($created))->withRole($workspace?->roleOf($user));
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
