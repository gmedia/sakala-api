<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/** The class has no class link that still works. */
final class ClassroomJoinLinkMissingException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_JOIN_LINK_MISSING';

    public const STATUS = 404;

    public const DESCRIPTION = 'The class has no class link, it was revoked, or it expired. `POST .../join-link` makes a new one.';

    public function __construct()
    {
        parent::__construct('Kelas ini belum punya tautan yang berlaku. Buat tautan baru.');
    }
}
