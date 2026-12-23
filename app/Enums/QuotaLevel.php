<?php

declare(strict_types=1);

namespace App\Enums;

/** How close to its limit a quota is. */
enum QuotaLevel: string
{
    /** WARNING_PERCENT of the limit or more, but below it. */
    case Warning = 'warning';

    /** The limit or more. */
    case Reached = 'reached';

    public const int WARNING_PERCENT = 80;

    /** Below this share a crossing is over, and the next one is news again (QuotaNoticePolicy). */
    public const int CLEAR_PERCENT = 70;

    private const int PERCENT = 100;

    /** Null below the warning, for a quota without a limit, and for one that allows nothing and holds nothing. */
    public static function of(int $used, ?int $limit): ?self
    {
        return match (true) {
            $limit === null, $used === 0 => null,
            $used >= $limit => self::Reached,
            self::isAtLeast($used, $limit, self::WARNING_PERCENT) => self::Warning,
            default => null,
        };
    }

    /** 0 for no level, higher for worse. */
    public static function rank(?self $level): int
    {
        return match ($level) {
            null => 0,
            self::Warning => 1,
            self::Reached => 2,
        };
    }

    public static function isAtLeast(int $used, int $limit, int $percent): bool
    {
        return $used * self::PERCENT >= $limit * $percent;
    }
}
