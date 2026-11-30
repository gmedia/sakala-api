<?php

declare(strict_types=1);

namespace App\Data\Classroom;

use App\Models\Classroom;

/**
 * A class as anyone holding its link sees it, before signing in.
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
    ) {}
}
