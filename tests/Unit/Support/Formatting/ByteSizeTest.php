<?php

declare(strict_types=1);

use App\Support\Formatting\ByteSize;

/*
 * Characterization of the size text against the fixture the Console shares
 * (src/lib/utils/byte-sizes.fixture.json there), so both write the same
 * string for the same bytes.
 */

/** @return array{cases: list<array{bytes: int, text: string}>, megabytes: list<array{megabytes: int, text: string}>} */
function byteSizeFixture(): array
{
    return json_decode((string) file_get_contents(base_path('tests/Fixtures/contracts/byte-sizes.json')), true, flags: JSON_THROW_ON_ERROR);
}

it('writes the shared fixture text for every byte count', function (): void {
    foreach (byteSizeFixture()['cases'] as $case) {
        expect(ByteSize::format($case['bytes']))->toBe($case['text'], "{$case['bytes']} bytes");
    }
});

it('writes the shared fixture text for quotas in MB', function (): void {
    foreach (byteSizeFixture()['megabytes'] as $case) {
        expect(ByteSize::megabytes($case['megabytes']))->toBe($case['text'], "{$case['megabytes']} MB");
    }
});

it('no longer writes the old one-decimal MB text', function (): void {
    // Before: number_format(..., 1, ',', '.').' MB' gave "5.120,0 MB" and "80,0 MB".
    expect(ByteSize::format(5 * 1024 ** 3))->toBe('5 GB')
        ->and(ByteSize::format(80 * 1024 ** 2))->toBe('80 MB');
});
