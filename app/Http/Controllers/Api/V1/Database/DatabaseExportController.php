<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Database;

use App\Actions\Database\DeleteDatabaseExportAction;
use App\Actions\Database\GetDatabaseExportStatusAction;
use App\Actions\Database\IssueDatabaseExportLinkAction;
use App\Actions\Database\RequestDatabaseExportAction;
use App\Exceptions\Database\DatabaseExportCredentialsNewException;
use App\Exceptions\Database\DatabaseExportGoneException;
use App\Exceptions\Database\DatabaseExportInProgressException;
use App\Exceptions\Database\DatabaseExportLimitReachedException;
use App\Exceptions\Database\DatabaseExportNotReadyException;
use App\Exceptions\Database\DatabaseExportOwnerNewException;
use App\Exceptions\Database\DatabaseExportsSuspendedException;
use App\Exceptions\Database\DatabaseExportStorageFullException;
use App\Exceptions\Database\DatabaseExportStorageUnavailableException;
use App\Exceptions\Database\DatabaseExportTooLargeException;
use App\Exceptions\Database\DatabaseExportUnavailableException;
use App\Exceptions\Database\DatabaseNotReadyException;
use App\Exceptions\TwoFactor\RecentAuthenticationRequiredException;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Database\DatabaseExportLinkResource;
use App\Http\Resources\Api\V1\Database\DatabaseExportResource;
use App\Http\Resources\Api\V1\Database\DatabaseExportStatusResource;
use App\Models\DatabaseExport;
use App\Models\ManagedDatabase;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Auth\RecentAuthentication;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Files with the contents of a managed database (docs/DATABASE.md, "Ekspor
 * isi database"). Owners of the workspace ask for them and take links, and
 * nobody else, not even an admin; DatabaseExportPolicy has the whole matrix.
 */
final class DatabaseExportController extends Controller
{
    /**
     * The newest export of the database and whether another may be asked for. Members see it too, without a link. 404
     * while exports are off for this installation or workspace.
     */
    public function show(Request $request, Workspace $workspace, ManagedDatabase $database, GetDatabaseExportStatusAction $action): DatabaseExportStatusResource
    {
        Gate::authorize('viewAny', [DatabaseExport::class, $database]);

        /** @var User $user */
        $user = $request->user();

        return new DatabaseExportStatusResource($action->handle($user, $workspace, $database));
    }

    /**
     * Ask for a file with the contents of the database. Owners only, after confirming who they are (`auth/confirm`).
     * Answers `202`; poll the status until it is `ready`. The workspace's previous file is deleted, and every owner is
     * told.
     *
     * @throws RecentAuthenticationRequiredException
     * @throws DatabaseExportCredentialsNewException
     * @throws DatabaseExportOwnerNewException
     * @throws DatabaseNotReadyException
     * @throws DatabaseExportsSuspendedException
     * @throws DatabaseExportUnavailableException
     * @throws DatabaseExportInProgressException
     * @throws DatabaseExportTooLargeException
     * @throws DatabaseExportLimitReachedException
     * @throws DatabaseExportStorageFullException
     */
    public function store(Request $request, Workspace $workspace, ManagedDatabase $database, RecentAuthentication $authentication, RequestDatabaseExportAction $action): JsonResponse
    {
        Gate::authorize('create', [DatabaseExport::class, $database]);

        /** @var User $user */
        $user = $request->user();
        $authentication->ensure($request->session(), $user);

        return (new DatabaseExportResource($action->handle($user, $workspace, $database)->load(DatabaseExportResource::RELATIONS)))
            ->response()
            ->setStatusCode(202);
    }

    /**
     * A link that downloads the file, for 5 minutes. Owners only, and only after a confirmation (`auth/confirm`) made
     * since the export was asked for; signing in before that does not count. Recorded in the audit trail before the link
     * is made, never cached; the first link tells every owner.
     *
     * @throws RecentAuthenticationRequiredException
     * @throws DatabaseExportCredentialsNewException
     * @throws DatabaseExportOwnerNewException
     * @throws DatabaseExportsSuspendedException
     * @throws DatabaseExportNotReadyException
     * @throws DatabaseExportGoneException
     * @throws DatabaseExportStorageUnavailableException
     */
    public function link(Request $request, Workspace $workspace, ManagedDatabase $database, DatabaseExport $export, IssueDatabaseExportLinkAction $action): JsonResponse
    {
        Gate::authorize('link', [$export, $database]);

        /** @var User $user */
        $user = $request->user();

        return (new DatabaseExportLinkResource($action->handle($user, $export, $request->session())))
            ->response()
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Stop the export, or delete its file early. Owners and admins. Works while exports are off, and changes nothing for
     * one that already ended.
     */
    public function destroy(Request $request, Workspace $workspace, ManagedDatabase $database, DatabaseExport $export, DeleteDatabaseExportAction $action): DatabaseExportResource
    {
        Gate::authorize('delete', [$export, $database]);

        /** @var User $user */
        $user = $request->user();

        return new DatabaseExportResource($action->handle($user, $export)->load(DatabaseExportResource::RELATIONS));
    }
}
