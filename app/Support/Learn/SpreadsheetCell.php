<?php

declare(strict_types=1);

namespace App\Support\Learn;

use League\Csv\EscapeFormula;

/**
 * Values from a CSV roster echoed back to the teacher (ADR-026, design
 * section 5), and later exported. A value starting with `=`, `+`, `-`, `@`,
 * a tab, or a carriage return becomes a formula when pasted or exported into
 * a spreadsheet (CSV injection, OWASP), so league/csv's EscapeFormula gives
 * it a leading `'`, which spreadsheets read as "this is text". A value that
 * already starts with `'` gets one more, so the marker cannot be smuggled
 * in. The stored value is never changed; only output is. A thin wrapper, so
 * a CSV export (slice A5) escapes exactly like the preview.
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
