<?php

declare(strict_types=1);

namespace App\Data\Classroom;

use App\Models\Classroom;

/**
 * A class as the holder of its link sees it before joining.
 */
final readonly class ClassroomInviteData
{
    /**
     * @param  list<string>  $teacherNames
     */
    public function __construct(
        public Classroom $classroom,
        public string $hostName,
        public array $teacherNames,
        /** The caller's class seat when already a participant. */
        public ?string $seatWorkspaceId,
        /** The code joining would answer now, or null when it would succeed. */
        public ?string $joinErrorCode,
    ) {}
}
