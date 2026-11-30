<?php

declare(strict_types=1);

namespace App\Data\Classroom;

/** A CSV roster that could be read: its separator and its data rows. */
final readonly class ClassroomRosterFileData
{
    /**
     * @param  ','|';'  $delimiter
     * @param  list<ClassroomRosterRowData>  $rows
     */
    public function __construct(
        public string $delimiter,
        public array $rows,
    ) {}
}
