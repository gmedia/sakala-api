<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The `page` parameter of a list with numbered pages, next to `integer` and
 * `min:1`: refuses a page whose row offset would overflow the database's
 * 64-bit integer, which made the query fail. A page beyond the list below
 * that is still an empty page, as before.
 *
 * A rule object, so the OpenAPI schema gets no `maximum`: every value refused
 * here always failed, so no client can depend on one.
 */
final class PageNumber implements ValidationRule
{
    /** With at most 50 rows per page, the offset stays well below 2^63. */
    public const MAX = 100_000_000_000_000_000;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (filter_var($value, FILTER_VALIDATE_INT) > self::MAX) {
            $fail('Nomor halaman terlalu besar.');
        }
    }
}
