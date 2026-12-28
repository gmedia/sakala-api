<?php

declare(strict_types=1);

namespace App\Exceptions\Abuse;

final class AppealAlreadyOpenException extends AbuseReportRuleException
{
    public const CODE = 'APPEAL_ALREADY_OPEN';

    public const DESCRIPTION = 'Somebody already appealed this suspension and an admin has not decided yet, also when a request is sent twice.';

    public function __construct()
    {
        parent::__construct('Penangguhan ini sudah punya banding yang menunggu keputusan admin.');
    }
}
