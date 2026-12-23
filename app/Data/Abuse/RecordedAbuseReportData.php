<?php

declare(strict_types=1);

namespace App\Data\Abuse;

use App\Enums\AbuseReportCategory;
use App\Enums\AbuseReportSeverity;
use App\Enums\AbuseReportSource;
use App\Support\Abuse\ReportedUrl;

/** A report an admin types in. */
final readonly class RecordedAbuseReportData
{
    public function __construct(
        public AbuseReportSource $source,
        public AbuseReportCategory $category,
        public ?AbuseReportSeverity $severity,
        public ?ReportedUrl $target,
        public ?string $projectId,
        public ?string $description,
        public ?string $reporterEmail,
        public ?string $reporterName,
        public ?string $idempotencyKey,
    ) {}
}
