<?php

declare(strict_types=1);

namespace App\Support\Formatting;

use Illuminate\Support\Number;

/**
 * Sizes for people, the one way the API writes them (emails, notifications,
 * error messages): binary steps of 1024 labelled B, KB, MB, GB, TB, like the
 * quotas, with at most one decimal in Indonesian (`512 MB`, `1,5 GB`, `5 GB`).
 *
 * The Console writes the same string for the same bytes; both repositories
 * pin it with the same fixture, tests/Fixtures/contracts/byte-sizes.json.
 * Number::fileSize() is not used: its locale is global, and it steps up at
 * 0.9 of the next unit (922 MB reads `0.9 GB`).
 */
final class ByteSize
{
    public const BYTES_PER_UNIT = 1024;

    public const BYTES_PER_MEGABYTE = self::BYTES_PER_UNIT * self::BYTES_PER_UNIT;

    private const UNITS = ['B', 'KB', 'MB', 'GB', 'TB'];

    private const MEGABYTE_UNIT = 2;

    private const LOCALE = 'id';

    /** One decimal: rounded as `round(value * 10) / 10` on both sides, so they agree. */
    private const DECIMAL_FACTOR = 10;

    /** @param int|float $bytes A size, never negative. */
    public static function format(int|float $bytes): string
    {
        $value = (float) $bytes;
        $unit = 0;

        // Step up on the rounded value, so 1023,96 MB reads `1 GB`, not `1.024 MB`.
        while (self::rounded($value) >= self::BYTES_PER_UNIT && $unit < count(self::UNITS) - 1) {
            $value /= self::BYTES_PER_UNIT;
            $unit++;
        }

        return Number::format(self::rounded($value), maxPrecision: 1, locale: self::LOCALE).' '.self::UNITS[$unit];
    }

    /** A size typed in MB (a quota, a memory limit). Nothing reads `0 MB`, the unit it was set in, not `0 B`. */
    public static function megabytes(int $megabytes): string
    {
        return $megabytes === 0
            ? Number::format(0, locale: self::LOCALE).' '.self::UNITS[self::MEGABYTE_UNIT]
            : self::format($megabytes * self::BYTES_PER_MEGABYTE);
    }

    private static function rounded(float $value): float
    {
        return round($value * self::DECIMAL_FACTOR) / self::DECIMAL_FACTOR;
    }
}
