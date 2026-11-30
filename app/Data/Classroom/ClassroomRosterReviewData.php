<?php

declare(strict_types=1);

namespace App\Data\Classroom;

use App\Enums\ClassroomRosterRowStatus;

/** A CSV roster checked against a class: every row's outcome and the places left. */
final readonly class ClassroomRosterReviewData
{
    /**
     * @param  ','|';'  $delimiter
     * @param  list<ClassroomRosterRowResultData>  $rows
     */
    public function __construct(
        public string $delimiter,
        public array $rows,
        public int $placesLeft,
        public int $maxParticipants,
    ) {}

    public function count(ClassroomRosterRowStatus $status): int
    {
        return count($this->rowsWith($status));
    }

    /** @return list<ClassroomRosterRowResultData> */
    public function rowsWith(ClassroomRosterRowStatus $status): array
    {
        return array_values(array_filter($this->rows, static fn (ClassroomRosterRowResultData $row): bool => $row->status === $status));
    }

    /** Whether every ready row fits in the places left. */
    public function fits(): bool
    {
        return $this->count(ClassroomRosterRowStatus::Ready) <= $this->placesLeft;
    }
}
