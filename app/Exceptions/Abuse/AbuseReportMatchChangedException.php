<?php

declare(strict_types=1);

namespace App\Exceptions\Abuse;

final class AbuseReportMatchChangedException extends AbuseReportRuleException
{
    public const CODE = 'ABUSE_REPORT_MATCH_CHANGED';

    public const DESCRIPTION = 'The report is about another project than the one this action was meant for: somebody matched it again meanwhile. This request did nothing; reload the report, also after a retry, to see what an earlier one did.';

    public function __construct()
    {
        parent::__construct('Laporan ini sudah dihubungkan ke proyek lain. Muat ulang sebelum bertindak.');
    }
}
