<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/** An admin ended the class; only an admin opens it again (ADR-026, slice A6). */
final class ClassroomEndedByAdminException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_ENDED_BY_ADMIN';

    public const STATUS = 409;

    public const DESCRIPTION = 'An admin ended the class (`POST admin/classrooms/{classroom}/end`), so its teachers cannot change `ends_at`. Only an admin opens it again (`POST admin/classrooms/{classroom}/reopen`). Nothing changed, the other fields of the request included.';

    public function __construct()
    {
        parent::__construct('Kelas ini diakhiri admin Sakala, jadi tanggal selesainya tidak bisa diubah. Hubungi admin bila kelas perlu dibuka lagi.');
    }
}
