<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Token;

use App\Actions\ApiToken\RevokeApiTokenAction;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\Token\CurrentApiTokenResource;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Models\Workspace;
use App\Support\ApiToken\ApiTokenAudit;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The token a request is made with. Needs no scope: any valid token may read
 * and revoke itself.
 */
final class TokenController extends Controller
{
    /**
     * Show the token the request is made with.
     *
     * Its name, scopes, workspace and the owner's role there, the owner, and when it expires. A client calls this
     * after login to check the token and to warn before it expires.
     *
     * @throws AuthenticationException
     */
    public function show(Request $request): CurrentApiTokenResource
    {
        [$user, $token] = $this->current($request);
        /** @var Workspace|null $workspace */
        $workspace = Workspace::query()->find($token->workspace_id);
        $role = $workspace?->roleOf($user);

        // Authentication already required a membership; a removal in between fails closed.
        if ($workspace === null || $role === null) {
            throw new AuthenticationException;
        }

        return new CurrentApiTokenResource($token, $user, $workspace, $role);
    }

    /**
     * Revoke the token the request is made with.
     *
     * A hard delete, like revoking it in the Console: the next request with it gets 401 `TOKEN_INVALID`. Recorded as
     * `api_token.revoked` with reason `self`.
     *
     * @throws AuthenticationException
     */
    public function destroy(Request $request, RevokeApiTokenAction $action): Response
    {
        [$user, $token] = $this->current($request);

        $action->handle($user, (int) $token->id, ApiTokenAudit::REASON_SELF);

        return response()->noContent();
    }

    /**
     * @return array{User, PersonalAccessToken}
     *
     * @throws AuthenticationException
     */
    private function current(Request $request): array
    {
        $user = $request->user();
        $token = $user instanceof User ? $user->currentAccessToken() : null;

        if (! $user instanceof User || ! $token instanceof PersonalAccessToken) {
            throw new AuthenticationException;
        }

        return [$user, $token];
    }
}
