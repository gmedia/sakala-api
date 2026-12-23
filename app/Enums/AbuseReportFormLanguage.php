<?php

declare(strict_types=1);

namespace App\Enums;

/** Which of the public site's report pages a form was sent from, so the answer goes back to the same one. */
enum AbuseReportFormLanguage: string
{
    case Indonesian = 'id';
    case English = 'en';

    public function formPath(): string
    {
        return match ($this) {
            self::Indonesian => '/lapor',
            self::English => '/en/report',
        };
    }

    public function thanksPath(): string
    {
        return match ($this) {
            self::Indonesian => '/lapor/terima-kasih',
            self::English => '/en/report/thank-you',
        };
    }
}
