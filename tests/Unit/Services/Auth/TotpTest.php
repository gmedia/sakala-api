<?php

declare(strict_types=1);

use App\Services\Auth\RecoveryCodes;
use App\Services\Auth\Totp;
use Carbon\CarbonImmutable;

/** The SHA-1 secret of RFC 6238, appendix B, in base32. */
const RFC_6238_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

// The appendix lists 8 digits; an authenticator app shows the last 6.
test('codes match the RFC 6238 test vectors', function (int $time, string $code): void {
    $this->travelTo(CarbonImmutable::createFromTimestampUTC($time));

    expect(app(Totp::class)->matchingStep(RFC_6238_SECRET, $code))->toBe(intdiv($time, 30));
})->with([
    [59, '287082'],
    [1111111109, '081804'],
    [1111111111, '050471'],
    [1234567890, '005924'],
    [2000000000, '279037'],
    [20000000000, '353130'],
]);

test('a code is accepted one step early or late and no further', function (int $steps, bool $accepted): void {
    $secret = app(Totp::class)->generateSecret();
    $step = app(Totp::class)->matchingStep($secret, totpCode($secret, $steps));

    expect($step !== null)->toBe($accepted);
})->with([[-2, false], [-1, true], [0, true], [1, true], [2, false]]);

test('a code is refused at or before the last used step', function (): void {
    $totp = app(Totp::class);
    $secret = $totp->generateSecret();
    $now = intdiv(now()->getTimestamp(), Totp::STEP_SECONDS);

    expect($totp->matchingStep($secret, totpCode($secret), $now))->toBeNull()
        ->and($totp->matchingStep($secret, totpCode($secret, -1), $now))->toBeNull()
        ->and($totp->matchingStep($secret, totpCode($secret, 1), $now))->toBe($now + 1);
});

test('the secret is 160 bits and the address carries the issuer and the account', function (): void {
    $secret = app(Totp::class)->generateSecret();
    $uri = app(Totp::class)->uri($secret, 'rani+tim@example.test');
    parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);

    expect($secret)->toMatch('/^[A-Z2-7]{32}$/')
        ->and($uri)->toStartWith('otpauth://totp/Sakala:rani%2Btim%40example.test?')
        ->and($query['secret'])->toBe($secret)
        ->and($query['issuer'])->toBe('Sakala');
});

test('recovery codes are ten distinct Crockford codes, and typing slips are forgiven', function (): void {
    $codes = app(RecoveryCodes::class)->generate();

    expect($codes)->toHaveCount(10)
        ->and(array_unique($codes))->toHaveCount(10)
        ->and($codes)->each->toMatch('/^[0-9A-HJKMNP-TV-Z]{5}-[0-9A-HJKMNP-TV-Z]{5}$/')
        ->and(RecoveryCodes::normalize(' 7k2qm x9d4t '))->toBe('7K2QM-X9D4T')
        ->and(RecoveryCodes::normalize('oil01-abcde'))->toBe('01101-ABCDE');
});
