<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/**
 * The project moved to another workspace between reading the request and
 * locking it (ADR-026, slice A5): its limits were counted against the old
 * workspace, so nothing was created. Repeating the request counts the new one.
 */
final class ProjectMovedException extends ClassroomRuleException
{
    public const CODE = 'PROJECT_MOVED';

    public const STATUS = 409;

    public const DESCRIPTION = 'The project was moved to another workspace while this request was on its way, so nothing was created. Send the request again; it is then counted against the workspace the project is in now.';

    public function __construct()
    {
        parent::__construct('Proyek ini baru saja dipindahkan ke workspace lain. Coba lagi.');
    }
}
