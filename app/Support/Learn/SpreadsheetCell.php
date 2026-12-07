<?php

declare(strict_types=1);

namespace App\Support\Learn;

use League\Csv\EscapeFormula;

/**
 * A value from a CSV roster written into a file a spreadsheet opens (ADR-026,
 * design section 5), such as the roster export of slice A5. A value starting
 * with `=`, `+`, `-`, `@`, a tab, or a carriage return becomes a formula
 * there (CSV injection, OWASP), so league/csv's EscapeFormula gives it a
 * leading `'`, which spreadsheets read as "this is text". A value that
 * already starts with `'` gets one more, so the marker cannot be smuggled
 * in. JSON responses never use this: they carry the value as written and
 * the Console renders it as text (design section 20, Console #188 item 6).
 * The stored value is never changed; only file output is.
 */
final class SpreadsheetCell
{
    public static function neutralize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        /** @var string */
        return (new EscapeFormula)->escapeRecord([$value])[0];
    }
}
