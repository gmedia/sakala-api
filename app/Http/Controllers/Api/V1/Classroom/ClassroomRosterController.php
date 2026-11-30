<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Classroom;

use App\Actions\Classroom\ImportClassroomRosterAction;
use App\Actions\Classroom\PreviewClassroomRosterAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Classroom\ClassroomRosterRequest;
use App\Http\Resources\Api\V1\Classroom\ClassroomRosterImportResource;
use App\Http\Resources\Api\V1\Classroom\ClassroomRosterPreviewResource;
use App\Models\Classroom;
use App\Models\User;

/**
 * CSV rosters (ADR-026): check a file, then invite its ready rows by email. Teachers only; both send the same
 * `multipart/form-data` file, so nothing is kept between the two steps.
 */
final class ClassroomRosterController extends Controller
{
    /**
     * Check a CSV roster without inviting anyone: every row's outcome, with its spreadsheet row number, and the
     * places left. Values that start like a spreadsheet formula come back with a leading `'`.
     *
     * @scramble-return ClassroomRosterPreviewResource
     */
    public function preview(ClassroomRosterRequest $request, Classroom $classroom, PreviewClassroomRosterAction $action): ClassroomRosterPreviewResource
    {
        return new ClassroomRosterPreviewResource($action->handle($classroom, $request->contents()));
    }

    /**
     * Invite the ready rows of a CSV roster: each gets an invitation email valid 14 days. All or nothing when the
     * rows do not fit in the places left or would pass a daily email limit. Sending the same file again invites
     * nobody twice. `503 EMAIL_DELIVERY_UNAVAILABLE` while the installation cannot send email.
     *
     * @scramble-return ClassroomRosterImportResource
     */
    public function import(ClassroomRosterRequest $request, Classroom $classroom, ImportClassroomRosterAction $action): ClassroomRosterImportResource
    {
        /** @var User $user */
        $user = $request->user();

        return new ClassroomRosterImportResource($action->handle($user, $classroom, $request->contents()));
    }
}
