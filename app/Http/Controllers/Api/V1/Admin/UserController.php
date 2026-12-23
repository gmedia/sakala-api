<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Admin\ChangeUserRoleAction;
use App\Actions\Admin\GetAdminUserCollectionAction;
use App\Actions\Admin\GetAdminUserDetailAction;
use App\Actions\Admin\ResetUserTwoFactorAction;
use App\Actions\Admin\SetUserTeamLimitAction;
use App\Actions\Workspace\AssignLimitProfileAction;
use App\Actions\Workspace\CreatePersonalWorkspaceAction;
use App\Exceptions\TwoFactor\RecentAuthenticationRequiredException;
use App\Exceptions\TwoFactor\TwoFactorNotEnabledException;
use App\Exceptions\TwoFactor\TwoFactorResetTargetIsAdminException;
use App\Exceptions\TwoFactor\TwoFactorSelfResetException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\AssignLimitProfileRequest;
use App\Http\Requests\Api\V1\Admin\IndexAdminUserRequest;
use App\Http\Requests\Api\V1\Admin\ResetUserTwoFactorRequest;
use App\Http\Requests\Api\V1\Admin\UpdateUserRoleRequest;
use App\Http\Requests\Api\V1\Admin\UpdateUserTeamLimitRequest;
use App\Http\Resources\Api\V1\Admin\AdminUserDetailResource;
use App\Http\Resources\Api\V1\Admin\AdminUserResource;
use App\Http\Resources\Api\V1\Admin\AdminWorkspaceResource;
use App\Models\User;
use App\Services\Auth\RecentAuthentication;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class UserController extends Controller
{
    /**
     * Accounts, newest first.
     */
    public function index(IndexAdminUserRequest $request, GetAdminUserCollectionAction $action): AnonymousResourceCollection
    {
        return AdminUserResource::collection($action->handle($request->toData()));
    }

    /**
     * An account with its workspaces and roles, personal workspace limits, and recent audit events.
     */
    public function show(User $user, GetAdminUserDetailAction $action): AdminUserDetailResource
    {
        return new AdminUserDetailResource($action->handle($user));
    }

    /**
     * Promote a user to admin or demote an admin.
     *
     * Answers 409 `ADMIN_SELF_DEMOTION` when demoting yourself and `LAST_ADMIN` when it would leave no admin. Setting
     * the role a user already has changes nothing and records nothing. An admin with two-factor authentication needs a
     * recent login or confirmation: a new admin could do whatever this one had to confirm.
     *
     * @throws RecentAuthenticationRequiredException
     */
    public function updateRole(
        UpdateUserRoleRequest $request,
        User $user,
        RecentAuthentication $recentAuthentication,
        ChangeUserRoleAction $action,
    ): AdminUserResource {
        /** @var User $admin */
        $admin = $request->user();
        $recentAuthentication->ensureWithTwoFactor($request, $admin);

        return new AdminUserResource($action->handle($admin, $user, $request->role(), $request->reason())->loadCount('projects'));
    }

    /**
     * Set how many teams a user may own, or `null` for the configured default.
     */
    public function updateTeamLimit(UpdateUserTeamLimitRequest $request, User $user, SetUserTeamLimitAction $action): AdminUserResource
    {
        /** @var User $admin */
        $admin = $request->user();

        return new AdminUserResource($action->handle($admin, $user, $request->maxOwnedTeams(), $request->reason())->loadCount('projects'));
    }

    /**
     * Remove a user's two-factor authentication, for an owner who lost the device and the recovery codes.
     *
     * Ends every session of the account, revokes its API tokens, and tells the owner in-app and by email. Needs a
     * recent login or confirmation of the admin (`POST /api/v1/auth/confirm`). Not for the own account, and not for
     * another admin before their role is taken away.
     *
     * @throws RecentAuthenticationRequiredException
     * @throws TwoFactorSelfResetException
     * @throws TwoFactorResetTargetIsAdminException
     * @throws TwoFactorNotEnabledException
     */
    public function resetTwoFactor(
        ResetUserTwoFactorRequest $request,
        User $user,
        RecentAuthentication $recentAuthentication,
        ResetUserTwoFactorAction $action,
    ): AdminUserResource {
        /** @var User $admin */
        $admin = $request->user();
        $recentAuthentication->ensure($request->session(), $admin);

        return new AdminUserResource($action->handle($admin, $user, $request->reason())->loadCount('projects'));
    }

    /**
     * Attach a limit profile to the user's personal workspace, or `null` to return to the personal default.
     */
    public function assignLimitProfile(
        AssignLimitProfileRequest $request,
        User $user,
        CreatePersonalWorkspaceAction $personalWorkspace,
        AssignLimitProfileAction $action,
    ): AdminWorkspaceResource {
        /** @var User $admin */
        $admin = $request->user();

        $workspace = $action->handle($admin, $personalWorkspace->handle($user), $request->limitProfile(), $request->reason());

        return new AdminWorkspaceResource($workspace->load(['limitProfile', 'personalUser:id,name,username'])->loadCount(['members', 'projects']));
    }
}
