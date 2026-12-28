<?php

declare(strict_types=1);

namespace App\Exceptions\Abuse;

final class AbuseReasonNamesReporterException extends AbuseReportRuleException
{
    public const CODE = 'ABUSE_REASON_NAMES_REPORTER';

    public const STATUS = 422;

    public const DESCRIPTION = 'The reason contains the reporter\'s name or email address, and the people of the project may read it.';

    public function __construct()
    {
        parent::__construct('Alasan ini memuat nama atau email pelapor, padahal pengelola proyek bisa membacanya. Hapus dulu dari teksnya.');
    }
}
