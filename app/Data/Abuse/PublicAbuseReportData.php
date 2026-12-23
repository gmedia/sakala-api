<?php

declare(strict_types=1);

namespace App\Data\Abuse;

use App\Enums\AbuseReportCategory;
use App\Support\Abuse\ReportedUrl;

/** What someone sent through the public form. All text is untrusted. */
final readonly class PublicAbuseReportData
{
    public function __construct(
        public ReportedUrl $target,
        public AbuseReportCategory $category,
        public string $description,
        public ?string $reporterEmail,
        public ?string $reporterName,
        #[\SensitiveParameter]
        public string $turnstileToken,
    ) {}
}
