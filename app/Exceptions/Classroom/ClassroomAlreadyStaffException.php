<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/** One staff row per person per class (unique index `classroom_staff (classroom_id, user_id)`). */
final class ClassroomAlreadyStaffException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_ALREADY_STAFF';

    public const STATUS = 409;

    public const DESCRIPTION = 'The account is already a teacher or mentor of this class. Change its role with `PATCH` instead. Nothing changed.';

    public function __construct()
    {
        parent::__construct('Orang ini sudah menjadi staf kelas ini. Ubah perannya kalau perlu.');
    }
}
