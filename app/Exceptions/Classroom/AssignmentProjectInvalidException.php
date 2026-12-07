<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/**
 * The project is not one of the caller's own class seat for this class: in
 * another workspace (another participant's seat, a personal workspace, a
 * team), deleted, or not there at all. One answer for all, so the endpoint
 * says nothing about projects the caller cannot see.
 */
final class AssignmentProjectInvalidException extends ClassroomRuleException
{
    public const CODE = 'ASSIGNMENT_PROJECT_INVALID';

    public const STATUS = 422;

    public const DESCRIPTION = 'The project is not in the caller\'s class seat for this class (another seat, a personal or team workspace, deleted, or no such project). The same answer for every case.';

    public function __construct()
    {
        parent::__construct('Proyek itu tidak ada di ruang pesertamu untuk kelas ini. Pilih proyek dari ruang peserta kelas ini.');
    }
}
