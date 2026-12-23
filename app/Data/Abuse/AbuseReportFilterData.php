<?php

declare(strict_types=1);

namespace App\Data\Abuse;

use App\Enums\AbuseReportCategory;
use App\Enums\AbuseReportSource;
use App\Enums\AbuseReportStatus;

final readonly class AbuseReportFilterData
{
    public function __construct(
        public int $page,
        public int $perPage,
        public ?string $search,
        public ?AbuseReportStatus $status,
        public ?bool $open,
        public ?AbuseReportSource $source,
        public ?AbuseReportCategory $category,
        public ?bool $matched,
        public ?string $projectId,
    ) {}
}
