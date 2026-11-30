<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/**
 * One answer for a token that never existed, was replaced, was revoked, or
 * expired, so the answer says nothing about which tokens were ever valid.
 */
final class ClassroomInviteInvalidException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_INVITE_INVALID';

    public const STATUS = 404;

    public const DESCRIPTION = 'The class link is wrong, was replaced or revoked by the teacher, or expired. The answer is the same in every case.';

    public function __construct()
    {
        parent::__construct('Tautan kelas ini tidak berlaku. Minta tautan baru ke pengajarmu.');
    }
}
