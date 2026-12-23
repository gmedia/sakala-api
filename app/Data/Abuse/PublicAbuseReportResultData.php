<?php

declare(strict_types=1);

namespace App\Data\Abuse;

use App\Enums\AbuseReportFormError;

/** Either the reference of the kept report, or why there is none. */
final readonly class PublicAbuseReportResultData
{
    private function __construct(
        public ?string $reference,
        public ?AbuseReportFormError $error,
    ) {}

    public static function kept(string $reference): self
    {
        return new self($reference, null);
    }

    public static function refused(AbuseReportFormError $error): self
    {
        return new self(null, $error);
    }
}
