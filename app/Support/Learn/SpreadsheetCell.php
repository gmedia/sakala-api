<?php

declare(strict_types=1);

namespace App\Support\Learn;

/**
 * Values from a CSV roster echoed back to the teacher (ADR-026, design
 * section 5). A value starting with `=`, `+`, `-`, `@`, a tab, or a carriage
 * return becomes a formula when pasted or exported into a spreadsheet
 * (CSV injection, OWASP), so it gets a leading `'`, which spreadsheets read as
 * "this is text". The stored value is never changed; only output is.
 */
final class SpreadsheetCell
{
    public const FORMULA_PREFIXES = ['=', '+', '-', '@', "\t", "\r"];

    public const TEXT_MARKER = "'";

    public static function neutralize(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        return in_array($value[0], self::FORMULA_PREFIXES, true) ? self::TEXT_MARKER.$value : $value;
    }
}
