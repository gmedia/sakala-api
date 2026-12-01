<?php

declare(strict_types=1);

namespace App\Data\Classroom;

use App\Enums\ClassroomRosterIssue;
use App\Enums\ClassroomRosterRowStatus;

/**
 * What importing one CSV row would do. `email` is lower-cased; the student
 * number is null when the class does not ask for one.
 */
final readonly class ClassroomRosterRowResultData
{
    /** @param list<ClassroomRosterIssue> $issues */
    public function __construct(
        public int $line,
        public string $name,
        public string $email,
        public ?string $studentNumber,
        public ClassroomRosterRowStatus $status,
        public array $issues,
    ) {}
}
