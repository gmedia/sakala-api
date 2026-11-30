<?php

declare(strict_types=1);

namespace App\Data\Classroom;

use Carbon\CarbonImmutable;

/**
 * What a teacher sets on a class. On an update, a null field stays as it is.
 */
final readonly class ClassroomSettingsData
{
    public function __construct(
        public ?string $name = null,
        public ?CarbonImmutable $endsAt = null,
        public ?int $archiveDays = null,
        public ?bool $asksStudentNumber = null,
    ) {}

    /** @return array<string, mixed> Columns to write, without the fields left out. */
    public function attributes(): array
    {
        return array_filter([
            'name' => $this->name,
            'ends_at' => $this->endsAt,
            'archive_days' => $this->archiveDays,
            'asks_student_number' => $this->asksStudentNumber,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
