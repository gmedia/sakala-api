<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/**
 * Staff come from the host (ADR-026, design section 4): a teacher must be an
 * `owner` or `member` of it, a mentor any member.
 */
final class ClassroomStaffNotEligibleException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_STAFF_NOT_ELIGIBLE';

    public const STATUS = 422;

    public const DESCRIPTION = 'The account is not a member of the class\'s team, or is a `viewer` there and was asked to be a teacher. A teacher must be an owner or member of the team, a mentor any member. Nothing changed.';

    public function __construct(bool $asTeacher)
    {
        parent::__construct($asTeacher
            ? 'Pengajar harus pemilik atau anggota tim kelas ini. Undang orangnya ke tim dulu, atau jadikan mentor.'
            : 'Mentor harus anggota tim kelas ini. Undang orangnya ke tim dulu.');
    }
}
