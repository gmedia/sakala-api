<?php

declare(strict_types=1);

namespace App\Data\Usage;

/** What a workspace stored on a day, or on the counted days of a period. Null for a kind it had nothing of. */
final readonly class StorageUsageData
{
    public function __construct(
        /** Share of the hourly snapshots that exist and are complete; of a period, the lowest day. */
        public float $coverageRatio,
        public int $incompleteDays,
        public ?StoredBytesData $database,
        public ?StoredBytesData $bucket,
        /** `bytesMax` of the memory used, `byteHours` of the memory reserved. */
        public ?StoredBytesData $valkey,
    ) {}

    /**
     * Null without any counted day: unknown, not zero.
     *
     * @param  list<self>  $days
     */
    public static function total(array $days): ?self
    {
        if ($days === []) {
            return null;
        }

        return new self(
            min(array_column($days, 'coverageRatio')),
            array_sum(array_column($days, 'incompleteDays')),
            StoredBytesData::total(array_map(static fn (self $day): ?StoredBytesData => $day->database, $days)),
            StoredBytesData::total(array_map(static fn (self $day): ?StoredBytesData => $day->bucket, $days)),
            StoredBytesData::total(array_map(static fn (self $day): ?StoredBytesData => $day->valkey, $days)),
        );
    }
}
