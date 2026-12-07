<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/** Submitting records a deployment, so the linked project needs one. */
final class AssignmentNothingDeployedException extends ClassroomRuleException
{
    public const CODE = 'ASSIGNMENT_NOTHING_DEPLOYED';

    public const STATUS = 409;

    public const DESCRIPTION = 'The linked project has no active deployment and none queued or building, so there is nothing to submit. Deploy it first.';

    public function __construct()
    {
        parent::__construct('Proyekmu belum punya deployment yang berjalan atau sedang dibangun. Deploy dulu, lalu kumpulkan.');
    }
}
