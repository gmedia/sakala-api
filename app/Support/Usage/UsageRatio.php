<?php

declare(strict_types=1);

namespace App\Support\Usage;

/** Ratios as the usage tables store them, with four decimals. */
final class UsageRatio
{
    private const SCALE = 10_000;

    /** The most `variance_ratio` holds; anything near it means the two sides have nothing in common. */
    private const MAX_VARIANCE = 9999.0;

    /** Between 0 and 1, rounded down: an incomplete day never reads as complete. */
    public static function share(float $share): float
    {
        // Round away float noise first, or 0.29 * 10000 would become 2899.
        return floor(round(max(0.0, min(1.0, $share)) * self::SCALE, 6)) / self::SCALE;
    }

    /** Null when something was metered although nothing was observed. */
    public static function variance(int|float $metered, int|float $observed): ?float
    {
        $difference = abs($metered - $observed);

        if ($difference < PHP_FLOAT_EPSILON) {
            return 0.0;
        }

        return $observed <= 0 ? null : min(self::MAX_VARIANCE, round($difference / $observed, 4));
    }
}
