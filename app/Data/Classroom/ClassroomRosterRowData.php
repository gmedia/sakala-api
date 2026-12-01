<?php

declare(strict_types=1);

namespace App\Data\Classroom;

/**
 * One data row of a CSV roster as read, cells trimmed. `line` is the row
 * number a spreadsheet shows (the header is row 1, blank rows count).
 */
final readonly class ClassroomRosterRowData
{
    public function __construct(
        public int $line,
        public string $name,
        public string $email,
        public string $studentNumber,
        public bool $malformed,
    ) {}
}
