<?php

declare(strict_types=1);

namespace App\Exceptions\Abuse;

final class AppealNotAvailableException extends AbuseReportRuleException
{
    public const CODE = 'APPEAL_NOT_AVAILABLE';

    public const DESCRIPTION = 'The project is not suspended (any more), or its suspension has no record to appeal against. Email the abuse mailbox for the latter.';

    public function __construct()
    {
        parent::__construct('Tidak ada penangguhan yang bisa dibanding di proyek ini. Muat ulang halamannya. Kalau proyeknya masih ditangguhkan, kirim email ke admin Sakala.');
    }
}
