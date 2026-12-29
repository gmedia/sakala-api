<?php

declare(strict_types=1);

namespace App\Support\Abuse;

use App\Services\Abuse\AbuseReportRules;

/** How the people of a suspended project can object, in the texts that tell them about it. */
final class SuspensionContact
{
    /** Follows "Kalau menurutmu keputusan ini keliru, ". */
    public static function inApp(): string
    {
        $email = 'kirim email ke '.config('sakala.contact.abuse_email');

        return AbuseReportRules::enabled() ? "ajukan banding dari halaman proyek ini di Console, atau {$email}" : $email;
    }

    /** Follows that or "Kalau ada informasi baru, ", with `:address` for SakalaMailMessage::lineWithAddress(). */
    public static function inEmail(): string
    {
        $email = 'kirim email ke :address dari email akunmu, lalu sebutkan nama proyeknya';

        return AbuseReportRules::enabled() ? "ajukan banding dari halaman proyeknya di Console. Kamu juga bisa {$email}" : $email;
    }
}
