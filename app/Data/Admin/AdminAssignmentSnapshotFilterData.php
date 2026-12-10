<?php

declare(strict_types=1);

namespace App\Data\Admin;

final readonly class AdminAssignmentSnapshotFilterData
{
    public function __construct(
        public int $page,
        public int $perPage,
        public ?string $classroomId = null,
        public ?string $hostWorkspaceId = null,
    ) {}
}
