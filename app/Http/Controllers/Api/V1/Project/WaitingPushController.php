<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Project;

use App\Exceptions\Deployment\WaitingPushGoneException;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\User;
use App\Services\Deployment\WaitingPushes;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class WaitingPushController extends Controller
{
    /**
     * Cancel the push that waits for its turn.
     *
     * `deliveryId` is `waiting_push.delivery_id` of the project, so a newer push the caller has not seen is never
     * cancelled. The commit is not deployed; the next push deploys as usual. 409 `WAITING_PUSH_GONE` when that push
     * does not wait any more. Whoever may cancel a deployment may do this.
     *
     * @throws WaitingPushGoneException
     */
    public function destroy(Request $request, Project $project, string $deliveryId, WaitingPushes $waitingPushes): Response
    {
        Gate::authorize('cancelDeployment', $project);

        /** @var User $user */
        $user = $request->user();
        $waitingPushes->cancel($project, $deliveryId, $user);

        return response()->noContent();
    }
}
