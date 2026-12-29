<?php

declare(strict_types=1);

namespace App\Support\Institution;

use App\Data\Institution\CampusOfferData;
use App\Support\Formatting\ByteSize;

/**
 * Sentences that campus verification email and in-app notices share
 * (ADR-025), so both say the same thing.
 */
final class CampusLimitsCopy
{
    /**
     * When a verification ends while another profile (an admin's) sets the
     * personal workspace's limits: those limits never were the campus ones.
     */
    public const UNCHANGED = 'Batas workspace pribadimu tidak berubah, karena workspace itu tidak memakai batas kampus.';

    /** `1 database terkelola dengan total penyimpanan 256 MB`, from the installed profile. */
    public static function databases(CampusOfferData $offer): string
    {
        return "{$offer->maxDatabases} database terkelola dengan total penyimpanan ".ByteSize::megabytes($offer->maxDatabaseStorageMb);
    }

    /** `Alasan dari admin: ...`, ending in a full stop unless the admin wrote one. */
    public static function revokedReason(string $reason): string
    {
        $reason = trim($reason);

        return 'Alasan dari admin: '.(preg_match('/[.!?]$/u', $reason) === 1 ? $reason : "{$reason}.");
    }
}
