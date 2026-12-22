<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Token;

use App\Actions\Project\GetProjectCollectionAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Token\IndexTokenProjectRequest;
use App\Http\Resources\Api\V1\Project\GetCollectionProjectResource;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class TokenProjectController extends Controller
{
    /**
     * List the projects of the token's workspace.
     *
     * Newest first, the same items as the Console's list. `slug` narrows it to one project, which is how a
     * client turns a slug into the project's ID.
     */
    public function index(IndexTokenProjectRequest $request, GetProjectCollectionAction $action): AnonymousResourceCollection
    {
        return GetCollectionProjectResource::collection($action->handle($request->user(), $request->toData()));
    }
}
