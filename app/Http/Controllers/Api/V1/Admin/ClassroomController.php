<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Admin\AppointClassroomTeacherAction;
use App\Actions\Admin\EndClassroomByAdminAction;
use App\Actions\Admin\GetAdminClassroomCollectionAction;
use App\Actions\Admin\ReopenClassroomByAdminAction;
use App\Actions\Admin\RevokeClassroomStaffByAdminAction;
use App\Exceptions\Classroom\ClassroomNotEndedException;
use App\Exceptions\Classroom\ClassroomPurgedException;
use App\Exceptions\Classroom\ClassroomPurgeStartedException;
use App\Exceptions\Classroom\ClassroomStaffNotEligibleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\AdminReasonRequest;
use App\Http\Requests\Api\V1\Admin\AppointClassroomTeacherRequest;
use App\Http\Requests\Api\V1\Admin\IndexAdminClassroomRequest;
use App\Http\Requests\Api\V1\Admin\ReopenClassroomRequest;
use App\Http\Resources\Api\V1\Admin\AdminClassroomResource;
use App\Models\Classroom;
use App\Models\ClassroomStaff;
use App\Models\User;
use App\Support\Admin\AdminClassroomDetails;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Classes of every host, for admins (ADR-026, slice A6). Available whatever `SAKALA_LEARN_ENABLED` says, so an
 * admin can still end a class or sort out its teachers after the feature is switched off. No participant, student
 * number, or roster address is ever listed here. Every change needs a `reason`, stored in its audit event.
 */
final class ClassroomController extends Controller
{
    /** Classes of every host, newest first, with filters. */
    public function index(IndexAdminClassroomRequest $request, GetAdminClassroomCollectionAction $action): AnonymousResourceCollection
    {
        return AdminClassroomResource::collection($action->handle($request->toData()));
    }

    /**
     * One class, with its staff.
     *
     * @scramble-return AdminClassroomResource
     */
    public function show(Classroom $classroom): AdminClassroomResource
    {
        return new AdminClassroomResource(AdminClassroomDetails::load($classroom));
    }

    /**
     * End a class now and set `ended_by_admin_at`. A class still `active` ends the way a teacher ends it (`POST
     * app/classrooms/{classroom}/end`): `ends_at` becomes the current time (or stays when it has already passed),
     * `status` becomes `archived` with `purge_at` counted from the end, the seats' running projects sleep, and active
     * participants are told. Joining, links, deploys, and assignment writes answer `409 CLASSROOM_ARCHIVED`, the
     * teacher survey opens, and its teachers cannot move `ends_at` to open it again (`409 CLASSROOM_ENDED_BY_ADMIN`).
     * A class already `archived` or `purged` keeps its dates and only gets the mark. A class an admin already ended
     * is returned unchanged, without an audit event.
     *
     * @scramble-return AdminClassroomResource
     */
    public function end(AdminReasonRequest $request, Classroom $classroom, EndClassroomByAdminAction $action): AdminClassroomResource
    {
        /** @var User $admin */
        $admin = $request->user();

        return new AdminClassroomResource(AdminClassroomDetails::load($action->handle($admin, $classroom, $request->reason())));
    }

    /**
     * Open an ended class again with a new `ends_at`, and clear `ended_by_admin_at`, so its teachers manage the end
     * date again. The only way to undo `end`. The same rules as a teacher moving `ends_at`: an `archived` class
     * becomes `active` again (`archived_at` and `purge_at` cleared), its projects stay asleep until woken or
     * deployed, and the class link and invitations are not restored. `409 CLASSROOM_NOT_ENDED` for a class still
     * running, `409 CLASSROOM_PURGE_STARTED` once its `purge_at` has passed, `409 CLASSROOM_PURGED` once its
     * participant data is gone.
     *
     * @throws ClassroomNotEndedException
     * @throws ClassroomPurgedException
     * @throws ClassroomPurgeStartedException
     *
     * @scramble-return AdminClassroomResource
     */
    public function reopen(ReopenClassroomRequest $request, Classroom $classroom, ReopenClassroomByAdminAction $action): AdminClassroomResource
    {
        /** @var User $admin */
        $admin = $request->user();

        return new AdminClassroomResource(AdminClassroomDetails::load($action->handle($admin, $classroom, $request->endsAt(), $request->reason())));
    }

    /**
     * Make a member of the host a teacher of the class, for when its last teacher cannot be reached. `user_id` must be
     * an `owner` or `member` of the host team (`422 CLASSROOM_STAFF_NOT_ELIGIBLE` otherwise). A mentor becomes a
     * teacher; anyone else becomes staff and a viewer of every class seat. Someone already a teacher is left as is.
     *
     * @throws ClassroomStaffNotEligibleException
     *
     * @scramble-return AdminClassroomResource
     */
    public function appointTeacher(AppointClassroomTeacherRequest $request, Classroom $classroom, AppointClassroomTeacherAction $action): AdminClassroomResource
    {
        /** @var User $admin */
        $admin = $request->user();
        $action->handle($admin, $classroom, $request->userId(), $request->reason());

        return new AdminClassroomResource(AdminClassroomDetails::load($classroom));
    }

    /**
     * Take a teacher or mentor off the class, the last teacher included, which no other path allows. Their viewer
     * access to every class seat goes with it. A class left without a teacher shows no `teacher` in `staff` until an
     * admin appoints one; when it has not ended, the same request also clears its class link and revokes every
     * invitation not yet accepted, so nobody joins a class no teacher reviews. `{staff}` must belong to the class
     * (404 otherwise).
     *
     * @scramble-return AdminClassroomResource
     */
    public function revokeStaff(AdminReasonRequest $request, Classroom $classroom, ClassroomStaff $staff, RevokeClassroomStaffByAdminAction $action): AdminClassroomResource
    {
        /** @var User $admin */
        $admin = $request->user();
        $action->handle($admin, $classroom, $staff, $request->reason());

        return new AdminClassroomResource(AdminClassroomDetails::load($classroom));
    }
}
