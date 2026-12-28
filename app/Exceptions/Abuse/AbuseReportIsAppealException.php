<?php

declare(strict_types=1);

namespace App\Exceptions\Abuse;

final class AbuseReportIsAppealException extends AbuseReportRuleException
{
    public const CODE = 'ABUSE_REPORT_IS_APPEAL';

    public const DESCRIPTION = 'An appeal is decided with `lift-suspension` or `uphold-suspension`, never closed as an ordinary report.';

    public function __construct()
    {
        parent::__construct('Ini banding, bukan laporan. Putuskan dengan membuka atau menguatkan penangguhan.');
    }
}
