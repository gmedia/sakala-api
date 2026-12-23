<?php

declare(strict_types=1);

namespace App\Exceptions\Abuse;

use App\Enums\AbuseReportStatus;

final class AbuseReportClosedException extends AbuseReportRuleException
{
    public const CODE = 'ABUSE_REPORT_CLOSED';

    public const CONTEXT = ['status' => 'string'];

    public const DESCRIPTION = 'The report is already closed, for example by another admin or by the first of two clicks; `status` is how (`actioned`, `dismissed`, or `duplicate`).';

    public function __construct(
        public readonly AbuseReportStatus $status,
    ) {
        parent::__construct('Laporan ini sudah ditutup. Muat ulang untuk melihat hasilnya.');
    }

    /** @return array{status: string} */
    public function context(): array
    {
        return ['status' => $this->status->value];
    }
}
