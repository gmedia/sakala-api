<?php

declare(strict_types=1);

use App\Support\Learn\SpreadsheetCell;

// Kept for a CSV export of the roster (slice A5). JSON responses carry the
// values as written; only a file a spreadsheet opens needs the marker.

test('a value that starts like a formula gets a leading quote', function (string $value, string $expected): void {
    expect(SpreadsheetCell::neutralize($value))->toBe($expected);
})->with([
    'equals' => ['=HYPERLINK("http://evil.example")', '\'=HYPERLINK("http://evil.example")'],
    'plus' => ['+Budi', "'+Budi"],
    'minus' => ['-001', "'-001"],
    'at' => ['@Citra', "'@Citra"],
    'tab' => ["\t=1", "'\t=1"],
    'carriage return' => ["\r=1", "'\r=1"],
]);

test('a value that already starts with the text marker gets one more, so the marker cannot be smuggled in', function (): void {
    expect(SpreadsheetCell::neutralize("'=1+1"))->toBe("''=1+1");
});

test('plain values and null pass through', function (): void {
    expect(SpreadsheetCell::neutralize('Ani Lestari'))->toBe('Ani Lestari')
        ->and(SpreadsheetCell::neutralize('ani@example.test'))->toBe('ani@example.test')
        ->and(SpreadsheetCell::neutralize(null))->toBeNull();
});
