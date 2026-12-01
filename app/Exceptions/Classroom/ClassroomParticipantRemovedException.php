<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/**
 * A teacher removed the participant who owns this class seat (ADR-026,
 * slice A5): the seat stays for a while so its projects can move to the
 * personal workspace, but nothing new is deployed or created in it.
 */
final class ClassroomParticipantRemovedException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_PARTICIPANT_REMOVED';

    public const STATUS = 409;

    public const DESCRIPTION = 'The class seat belongs to a participant a teacher removed from the class: deploying and creating projects there are refused. Waking, reading, and moving a project to the personal workspace (`POST app/projects/{project}/move-to-personal`) still work until the seat is deleted.';

    public function __construct()
    {
        parent::__construct('Kamu sudah dikeluarkan dari kelas ini, jadi ruang peserta ini tidak bisa dipakai untuk deploy lagi. Pindahkan proyekmu ke workspace pribadi sebelum ruang ini dihapus.');
    }
}
