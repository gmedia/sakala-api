<?php

declare(strict_types=1);

namespace App\Exceptions\Abuse;

final class AbuseReportNotMatchedException extends AbuseReportRuleException
{
    public const CODE = 'ABUSE_REPORT_NOT_MATCHED';

    public const DESCRIPTION = 'The report has no project, so there is nothing to act on. Match it first with `project_id` on `triage`.';

    public function __construct()
    {
        parent::__construct('Laporan ini belum terhubung ke proyek mana pun. Pilih proyeknya dulu.');
    }
}
