<?php

declare(strict_types=1);

namespace App\Exceptions\Abuse;

final class AbuseReportNotAppealException extends AbuseReportRuleException
{
    public const CODE = 'ABUSE_REPORT_NOT_APPEAL';

    public const DESCRIPTION = 'Only an appeal can be decided with `lift-suspension` or `uphold-suspension`.';

    public function __construct()
    {
        parent::__construct('Laporan ini bukan banding, jadi tidak punya penangguhan untuk diputuskan.');
    }
}
