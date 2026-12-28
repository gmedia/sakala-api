<?php

declare(strict_types=1);

namespace App\Data\Abuse;

use App\Enums\AbuseReportCategory;
use App\Enums\AbuseReportSeverity;

/** What an admin changes on an open report; null leaves it as it is. */
final readonly class TriageAbuseReportData
{
    public function __construct(
        public ?AbuseReportCategory $category,
        public ?AbuseReportSeverity $severity,
        public ?string $projectId,
        public ?string $note,
    ) {}
}
