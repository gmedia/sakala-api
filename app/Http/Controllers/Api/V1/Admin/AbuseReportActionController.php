<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Abuse\DecideSuspensionAppealAction;
use App\Actions\Abuse\DisableReportedDomainAction;
use App\Actions\Abuse\GetAbuseReportDetailAction;
use App\Actions\Abuse\LockReportedResourceAction;
use App\Actions\Abuse\SuspendOwnerProjectsAction;
use App\Actions\Abuse\SuspendReportedProjectAction;
use App\Exceptions\Abuse\AbuseReasonNamesReporterException;
use App\Exceptions\Abuse\AbuseReportClosedException;
use App\Exceptions\Abuse\AbuseReportMatchChangedException;
use App\Exceptions\Abuse\AbuseReportNotAppealException;
use App\Exceptions\Abuse\AbuseReportNotMatchedException;
use App\Exceptions\Abuse\AbuseTargetStateException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Abuse\DecideSuspensionAppealRequest;
use App\Http\Requests\Api\V1\Abuse\DisableReportedDomainRequest;
use App\Http\Requests\Api\V1\Abuse\LockReportedBucketRequest;
use App\Http\Requests\Api\V1\Abuse\LockReportedValkeyRequest;
use App\Http\Requests\Api\V1\Abuse\SuspendOwnerProjectsRequest;
use App\Http\Requests\Api\V1\Abuse\SuspendReportedProjectRequest;
use App\Http\Resources\Api\V1\Abuse\AbuseReportDetailResource;
use App\Http\Resources\Api\V1\Abuse\OwnerSuspensionResource;
use App\Models\AbuseReport;
use App\Models\User;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * What an admin does about an abuse report. Each action also works from its
 * own admin page or command; from here it is written in the report as well,
 * and a `new` report becomes `triaging`. Closing the report is separate.
 */
final class AbuseReportActionController extends Controller
{
    public function __construct(
        private readonly GetAbuseReportDetailAction $detail,
    ) {}

    /**
     * Suspend the reported project, as `POST admin/projects/{project}/suspend` does. The project's people read
     * `reason` as it is. Also `409` with only `message`, as there: already suspended, a stop or sleep still running,
     * or a reused `Idempotency-Key`.
     *
     * @throws AbuseReportClosedException
     * @throws AbuseReportNotMatchedException
     * @throws AbuseReportMatchChangedException
     * @throws AbuseReasonNamesReporterException
     */
    #[HeaderParameter('Idempotency-Key', description: 'Unique key used to safely retry the request.', type: 'string', example: '550e8400-e29b-41d4-a716-446655440000')]
    public function suspendProject(SuspendReportedProjectRequest $request, AbuseReport $report, SuspendReportedProjectAction $action): AbuseReportDetailResource
    {
        /** @var User $admin */
        $admin = $request->user();

        return $this->present($action->handle($admin, $report, $request->projectId(), $request->toData()));
    }

    /**
     * Suspend every project in the workspaces one owner of the reported project owns, listed under `owners` in the
     * detail. Accounts themselves are not suspended. Each project is decided on its own; send the request again for
     * those that `failed`. `422` when `user_id` does not own the project's workspace.
     *
     * @return AnonymousResourceCollection<int, OwnerSuspensionResource>
     *
     * @throws AbuseReportClosedException
     * @throws AbuseReportNotMatchedException
     * @throws AbuseReportMatchChangedException
     * @throws AbuseReasonNamesReporterException
     */
    #[HeaderParameter('Idempotency-Key', description: 'Unique key used to safely retry the request.', type: 'string', example: '550e8400-e29b-41d4-a716-446655440000')]
    public function suspendOwnerProjects(SuspendOwnerProjectsRequest $request, AbuseReport $report, SuspendOwnerProjectsAction $action): AnonymousResourceCollection
    {
        /** @var User $admin */
        $admin = $request->user();

        return OwnerSuspensionResource::collection($action->handle($admin, $report, $request->ownerId(), $request->toData()));
    }

    /**
     * Disable a custom domain of the reported project, as `POST admin/custom-domains/{domain}/disable` does. The
     * project's people read `reason` as it is. `404` while `SAKALA_CUSTOM_DOMAINS_ENABLED` is off.
     *
     * @throws AbuseReportClosedException
     * @throws AbuseReportNotMatchedException
     * @throws AbuseReportMatchChangedException
     * @throws AbuseReasonNamesReporterException
     * @throws AbuseTargetStateException
     */
    public function disableDomain(DisableReportedDomainRequest $request, AbuseReport $report, DisableReportedDomainAction $action): AbuseReportDetailResource
    {
        /** @var User $admin */
        $admin = $request->user();

        return $this->present($action->handle($admin, $report, $request->domainId(), $request->reason()));
    }

    /**
     * Lock a bucket in the reported project's workspace: its key stops working once the node reports. The data stays.
     * Unlock with `php artisan buckets:unlock` on the server.
     *
     * @throws AbuseReportClosedException
     * @throws AbuseReportNotMatchedException
     * @throws AbuseReportMatchChangedException
     * @throws AbuseReasonNamesReporterException
     * @throws AbuseTargetStateException
     */
    public function lockBucket(LockReportedBucketRequest $request, AbuseReport $report, LockReportedResourceAction $action): AbuseReportDetailResource
    {
        /** @var User $admin */
        $admin = $request->user();

        return $this->present($action->bucket($admin, $report, $request->bucketId(), $request->reason()));
    }

    /**
     * Lock a Valkey store in the reported project's workspace: applications cannot log in once the node reports. The
     * data stays. Unlock with `php artisan valkeys:unlock` on the server.
     *
     * @throws AbuseReportClosedException
     * @throws AbuseReportNotMatchedException
     * @throws AbuseReportMatchChangedException
     * @throws AbuseReasonNamesReporterException
     * @throws AbuseTargetStateException
     */
    public function lockValkey(LockReportedValkeyRequest $request, AbuseReport $report, LockReportedResourceAction $action): AbuseReportDetailResource
    {
        /** @var User $admin */
        $admin = $request->user();

        return $this->present($action->valkey($admin, $report, $request->valkeyId(), $request->reason()));
    }

    /**
     * Decide an appeal by lifting the suspension, as `POST admin/projects/{project}/unsuspend` does. The project's
     * people read `message` as it is. Also `409` with only `message`, as there: the suspension is still being
     * carried out on the node, or a reused `Idempotency-Key`.
     *
     * @throws AbuseReportClosedException
     * @throws AbuseReportNotAppealException
     * @throws AbuseReportNotMatchedException
     * @throws AbuseReasonNamesReporterException
     */
    #[HeaderParameter('Idempotency-Key', description: 'Unique key used to safely retry the request.', type: 'string', example: '550e8400-e29b-41d4-a716-446655440000')]
    public function liftSuspension(DecideSuspensionAppealRequest $request, AbuseReport $report, DecideSuspensionAppealAction $action): AbuseReportDetailResource
    {
        /** @var User $admin */
        $admin = $request->user();

        return $this->present($action->lift($admin, $report, $request->toData()));
    }

    /**
     * Decide an appeal by keeping the suspension. The project's people read `message` as it is, and may appeal again.
     *
     * @throws AbuseReportClosedException
     * @throws AbuseReportNotAppealException
     * @throws AbuseReasonNamesReporterException
     */
    public function upholdSuspension(DecideSuspensionAppealRequest $request, AbuseReport $report, DecideSuspensionAppealAction $action): AbuseReportDetailResource
    {
        /** @var User $admin */
        $admin = $request->user();

        return $this->present($action->uphold($admin, $report, $request->decisionMessage()));
    }

    private function present(AbuseReport $report): AbuseReportDetailResource
    {
        return new AbuseReportDetailResource($this->detail->handle($report));
    }
}
