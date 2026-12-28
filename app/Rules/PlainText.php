<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Text from strangers: valid UTF-8 without control characters other than tab
 * and line breaks. PostgreSQL refuses the rest, and the failed query would
 * put the text in the application log.
 */
final class PlainText implements ValidationRule
{
    private const PATTERN = '/^[^\x00-\x08\x0B\x0C\x0E-\x1F\x7F]*$/Du';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match(self::PATTERN, $value) !== 1) {
            $fail('Isian ini memuat karakter yang tidak bisa disimpan.');
        }
    }
}
