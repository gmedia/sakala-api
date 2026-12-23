<?php

declare(strict_types=1);

namespace App\Data\Usage;

/** Database or bucket storage, or Valkey memory, of a day or a period. Null figures: it existed, but no size was ever known. */
final readonly class StoredBytesData
{
    public function __construct(
        public ?int $bytesMax,
        public ?int $byteHours,
    ) {}

    /**
     * Null when nothing of the kind was seen on any day.
     *
     * @param  list<self|null>  $days
     */
    public static function total(array $days): ?self
    {
        $seen = array_filter($days, static fn (?self $day): bool => $day !== null);
        $max = array_filter(array_column($seen, 'bytesMax'), static fn (?int $bytes): bool => $bytes !== null);
        $hours = array_filter(array_column($seen, 'byteHours'), static fn (?int $bytes): bool => $bytes !== null);

        return $seen === [] ? null : new self($max === [] ? null : max($max), $hours === [] ? null : array_sum($hours));
    }
}
