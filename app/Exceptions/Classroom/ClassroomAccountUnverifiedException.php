<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/** Joining a class needs a verified account email. */
final class ClassroomAccountUnverifiedException extends ClassroomRuleException
{
    public const CODE = 'EMAIL_VERIFICATION_REQUIRED';

    public const STATUS = 403;

    public const DESCRIPTION = 'The account email is not verified yet. Joining a class needs a verified one; reading the class link does not.';

    public function __construct()
    {
        parent::__construct('Verifikasi email akunmu dulu sebelum bergabung ke kelas.');
    }
}
