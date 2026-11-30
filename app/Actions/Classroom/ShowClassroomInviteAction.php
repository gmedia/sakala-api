<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Data\Classroom\ClassroomInviteData;
use App\Enums\ClassroomStaffRole;
use App\Exceptions\Classroom\ClassroomInviteInvalidException;
use App\Models\ClassroomStaff;
use App\Models\User;

/**
 * Reads a class from its link for a signed-in account, without joining:
 * the class name, the host's name, and the teachers' names, as the design
 * shows on the join page. Nothing about other participants. A link scanner
 * that opens it changes nothing.
 */
final class ShowClassroomInviteAction
{
    public function __construct(
        private readonly ClassroomJoinRules $joinRules,
    ) {}

    /**
     * @throws ClassroomInviteInvalidException
     */
    public function handle(User $user, string $token): ClassroomInviteData
    {
        $classroom = ClassroomJoinLinks::find($token);
        $host = $classroom->host()->firstOrFail();

        $teacherNames = ClassroomStaff::query()
            ->where('classroom_id', $classroom->id)
            ->where('role', ClassroomStaffRole::Teacher)
            ->with('user:id,name')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (ClassroomStaff $staff): string => (string) $staff->user?->name)
            ->filter(fn (string $name): bool => $name !== '')
            ->all();

        $refusal = $this->joinRules->refusal($user, $classroom);

        return new ClassroomInviteData(
            classroom: $classroom,
            hostName: $host->name,
            teacherNames: array_values($teacherNames),
            seatWorkspaceId: $this->joinRules->activeEnrollmentOf($user, $classroom)?->seat_workspace_id,
            joinErrorCode: $refusal === null ? null : $refusal::CODE,
        );
    }
}
