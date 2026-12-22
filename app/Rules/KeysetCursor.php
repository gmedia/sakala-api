<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use DateTimeImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Str;

/**
 * A cursor the endpoint itself handed out: Laravel's encoded cursor with
 * exactly the keyset columns the query sorts by, in that order, each of its
 * column's type. Laravel ignores a cursor it cannot decode (the first page
 * again) and fails inside the query on one of another shape, so both are
 * refused here.
 */
final class KeysetCursor implements ValidationRule
{
    /** The answer to a cursor the endpoint did not hand out. */
    public const INVALID_MESSAGE = 'Cursor tidak valid. Mulai lagi dari halaman pertama.';

    /**
     * How a cursor carries a time: Carbon's string form, which Laravel's
     * cursor paginator writes. Only this exact form is accepted; relative
     * times such as `+1 day` or `@1700000000` would reach PostgreSQL and fail
     * there.
     */
    private const TIME_FORMAT = 'Y-m-d H:i:s';

    /** The direction flag Laravel's cursor carries next to the keyset. */
    private const DIRECTION_KEY = '_pointsToNextItems';

    /** @param  non-empty-array<string, 'integer'|'time'|'uuid'>  $columns  keyset column => type, in the query's order */
    private function __construct(private readonly array $columns) {}

    /** Deployment logs and events, and the log of a scheduled run: `sequence`, then `id`. */
    public static function sequence(): self
    {
        return new self(['sequence' => 'integer', 'id' => 'integer']);
    }

    /** Runtime log search: `recorded_at`, then `id`. */
    public static function recordedAt(): self
    {
        return new self(['recorded_at' => 'time', 'id' => 'integer']);
    }

    /** Runs of a schedule: `created_at`, then the run's UUID. */
    public static function scheduleRun(): self
    {
        return new self(['created_at' => 'time', 'id' => 'uuid']);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $this->accepts($value)) {
            $fail(self::INVALID_MESSAGE);
        }
    }

    private function accepts(mixed $value): bool
    {
        $parameters = is_string($value) ? Cursor::fromEncoded($value)?->toArray() : null;

        if ($parameters === null || ! is_bool($parameters[self::DIRECTION_KEY] ?? null)) {
            return false;
        }

        unset($parameters[self::DIRECTION_KEY]);

        return array_keys($parameters) === array_keys($this->columns)
            && array_all($this->columns, static fn (string $type, string $column): bool => match ($type) {
                'integer' => is_int($parameters[$column]),
                'uuid' => is_string($parameters[$column]) && Str::isUuid($parameters[$column]),
                'time' => is_string($parameters[$column]) && self::isTime($parameters[$column]),
            });
    }

    /** Whether `$value` is a real time written exactly in TIME_FORMAT, in a year PostgreSQL has (it has no year 0). */
    private static function isTime(string $value): bool
    {
        $time = DateTimeImmutable::createFromFormat('!'.self::TIME_FORMAT, $value);

        return $time !== false && $time->format(self::TIME_FORMAT) === $value && (int) $time->format('Y') > 0;
    }
}
