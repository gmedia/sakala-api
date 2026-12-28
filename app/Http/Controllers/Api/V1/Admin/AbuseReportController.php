<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Abuse\AddAbuseReportNoteAction;
use App\Actions\Abuse\CloseAbuseReportAction;
use App\Actions\Abuse\GetAbuseReportCollectionAction;
use App\Actions\Abuse\GetAbuseReportDetailAction;
use App\Actions\Abuse\RecordAbuseReportAction;
use App\Actions\Abuse\TriageAbuseReportAction;
use App\Exceptions\Abuse\AbuseReportClosedException;
use App\Exceptions\Abuse\AbuseReportIsAppealException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Abuse\AbuseReportNoteRequest;
use App\Http\Requests\Api\V1\Abuse\DuplicateAbuseReportRequest;
use App\Http\Requests\Api\V1\Abuse\IndexAbuseReportRequest;
use App\Http\Requests\Api\V1\Abuse\RecordAbuseReportRequest;
use App\Http\Requests\Api\V1\Abuse\TriageAbuseReportRequest;
use App\Http\Resources\Api\V1\Abuse\AbuseReportDetailResource;
use App\Http\Resources\Api\V1\Abuse\AbuseReportResource;
use App\Models\AbuseReport;
use App\Models\User;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * The queue of abuse reports, for admins (docs/ABUSE.md). `404` while
 * `SAKALA_ABUSE_REPORTS_ENABLED` is off.
 */
final class AbuseReportController extends Controller
{
    public function __construct(
        private readonly GetAbuseReportDetailAction $detail,
    ) {}

    /** Abuse reports, newest first, with filters. */
    public function index(IndexAbuseReportRequest $request, GetAbuseReportCollectionAction $action): AnonymousResourceCollection
    {
        return AbuseReportResource::collection($action->handle($request->toData()));
    }

    /**
     * Type in a report that came by email, or something an admin found. The same `Idempotency-Key` from the same admin
     * returns the report made the first time, whatever the body.
     */
    #[HeaderParameter('Idempotency-Key', description: 'Unique key used to safely retry the request.', type: 'string', example: '550e8400-e29b-41d4-a716-446655440000')]
    public function store(RecordAbuseReportRequest $request, RecordAbuseReportAction $action): JsonResponse
    {
        /** @var User $admin */
        $admin = $request->user();

        return $this->present($action->handle($admin, $request->toData()))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /** One report with the reporter, the timeline, and what the actions can reach. */
    public function show(AbuseReport $report): AbuseReportDetailResource
    {
        return $this->present($report);
    }

    /**
     * Take an open report, or take it over, and correct its category, severity, or project. Whoever triages last is
     * the assignee. `422` for the category or project of a detector's report or an appeal.
     *
     * @throws AbuseReportClosedException
     */
    public function triage(TriageAbuseReportRequest $request, AbuseReport $report, TriageAbuseReportAction $action): AbuseReportDetailResource
    {
        /** @var User $admin */
        $admin = $request->user();

        return $this->present($action->handle($admin, $report, $request->toData()));
    }

    /** Add a note to the timeline, also of a closed report. */
    public function addNote(AbuseReportNoteRequest $request, AbuseReport $report, AddAbuseReportNoteAction $action): AbuseReportDetailResource
    {
        /** @var User $admin */
        $admin = $request->user();

        return $this->present($action->handle($admin, $report, $request->note()));
    }

    /**
     * Close a report that was acted on (`actioned`). Changes no project.
     *
     * @throws AbuseReportClosedException
     * @throws AbuseReportIsAppealException
     */
    public function resolve(AbuseReportNoteRequest $request, AbuseReport $report, CloseAbuseReportAction $action): AbuseReportDetailResource
    {
        /** @var User $admin */
        $admin = $request->user();

        return $this->present($action->resolve($admin, $report, $request->note()));
    }

    /**
     * Close a report that needs nothing done (`dismissed`).
     *
     * @throws AbuseReportClosedException
     * @throws AbuseReportIsAppealException
     */
    public function dismiss(AbuseReportNoteRequest $request, AbuseReport $report, CloseAbuseReportAction $action): AbuseReportDetailResource
    {
        /** @var User $admin */
        $admin = $request->user();

        return $this->present($action->dismiss($admin, $report, $request->note()));
    }

    /**
     * Close a report another one covers (`duplicate`). `422` when `duplicate_of` is this report, a duplicate itself,
     * an appeal, or gone.
     *
     * @throws AbuseReportClosedException
     * @throws AbuseReportIsAppealException
     */
    public function duplicate(DuplicateAbuseReportRequest $request, AbuseReport $report, CloseAbuseReportAction $action): AbuseReportDetailResource
    {
        /** @var User $admin */
        $admin = $request->user();

        return $this->present($action->duplicate($admin, $report, $request->originalId(), $request->note()));
    }

    private function present(AbuseReport $report): AbuseReportDetailResource
    {
        return new AbuseReportDetailResource($this->detail->handle($report));
    }
}
