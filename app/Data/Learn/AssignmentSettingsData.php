<?php

declare(strict_types=1);

namespace App\Data\Learn;

/**
 * What a teacher sets on an assignment, as columns. On an update only the
 * fields that were sent are present; `description` and
 * `template_repository` may be present as null to clear them.
 */
final readonly class AssignmentSettingsData
{
    /** @param array<string, mixed> $attributes column => value, only the fields that were sent */
    public function __construct(private array $attributes) {}

    /** @return array<string, mixed> */
    public function attributes(): array
    {
        return $this->attributes;
    }
}
