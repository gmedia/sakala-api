<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Data\Classroom\ClassroomInviteData;
use App\Enums\ClassroomStaffRole;
use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Exceptions\Classroom\ClassroomInviteInvalidException;
use App\Models\ClassroomStaff;

/**
 * Reads a class from its link, without a session (ADR-026): the class name,
 * the host's name, the teachers' names, whether it asks for a student number,
 * and when the link expires. Nothing about the reader, the participants, or
 * any ID. Opening it joins nobody, so a link scanner changes nothing.
 */
final class ShowClassroomInviteAction
{
    /**
     * @throws ClassroomInviteInvalidException
     * @throws ClassroomArchivedException
     */
    public function handle(string $token): ClassroomInviteData
    {
        $classroom = ClassroomJoinLinks::find($token);

        if (! $classroom->acceptsParticipants()) {
            throw new ClassroomArchivedException;
        }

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

        return new ClassroomInviteData(
            classroom: $classroom,
            hostName: $classroom->host()->firstOrFail()->name,
            teacherNames: array_values($teacherNames),
        );
    }
}
