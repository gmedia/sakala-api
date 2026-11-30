<?php

declare(strict_types=1);

namespace App\Data\Admin;

use App\Enums\InstitutionVerificationStatus;

final readonly class AdminInstitutionVerificationFilterData
{
    public function __construct(
        public int $page,
        public int $perPage,
        public ?string $search = null,
        public ?InstitutionVerificationStatus $status = null,
        public ?string $domain = null,
        public ?int $userId = null,
        public ?bool $stale = null,
    ) {}
}
