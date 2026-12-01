<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Admin\AppointClassroomTeacherAction;
use App\Actions\Admin\EndClassroomByAdminAction;
use App\Actions\Admin\GetAdminClassroomCollectionAction;
use App\Actions\Admin\RevokeClassroomStaffByAdminAction;
use App\Exceptions\Classroom\ClassroomStaffNotEligibleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\AdminReasonRequest;
use App\Http\Requests\Api\V1\Admin\AppointClassroomTeacherRequest;
use App\Http\Requests\Api\V1\Admin\IndexAdminClassroomRequest;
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
     * End a class now: `ends_at` becomes the current time, and the class is over from then on, as if its teacher had
     * ended it (joining, links, and assignment writes answer `409 CLASSROOM_ARCHIVED`; the teacher survey opens). A
     * class that has already ended is returned unchanged, without an audit event.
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
     * admin appoints one. `{staff}` must belong to the class (404 otherwise).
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
