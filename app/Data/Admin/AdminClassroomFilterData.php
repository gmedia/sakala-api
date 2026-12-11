<?php

declare(strict_types=1);

namespace App\Data\Admin;

use App\Enums\ClassroomStatus;

final readonly class AdminClassroomFilterData
{
    public function __construct(
        public int $page,
        public int $perPage,
        public ?string $search = null,
        public ?ClassroomStatus $status = null,
        public ?string $hostWorkspaceId = null,
    ) {}
}
