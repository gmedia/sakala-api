<?php

declare(strict_types=1);

use App\Rules\NetworkHost;

test('hosts without a port, scheme, or path are accepted', function (string $host): void {
    expect(NetworkHost::isValid($host))->toBeTrue();
})->with([
    'IPv4' => ['10.0.47.30'],
    'IPv6' => ['fd00::30'],
    'loopback IPv6' => ['::1'],
    'name' => ['db-01.internal'],
    'single label' => ['postgres'],
]);

test('anything else is refused', function (mixed $host): void {
    expect(NetworkHost::isValid($host))->toBeFalse();
})->with([
    'empty' => [''],
    'with a port' => ['10.0.47.30:5432'],
    'bracketed IPv6' => ['[fd00::30]'],
    'with a scheme' => ['postgres://db'],
    'with a path' => ['db/x'],
    'bad dotted quad' => ['10.0.0.300'],
    'leading hyphen' => ['-db.internal'],
    'too long' => [str_repeat('a', 63).'.'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 63)],
    'not a string' => [5432],
    'null' => [null],
]);

/*
 * Characterization: the hostname check moved from a hand-written regex to
 * PHP's FILTER_VALIDATE_DOMAIN with FILTER_FLAG_HOSTNAME. Every input below
 * gets the answer the old regex gave.
 */
const OLD_HOSTNAME_PATTERN = '/^(?=.{1,253}$)(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*$/D';

test('the hostname filter answers like the old regex', function (string $host): void {
    expect(NetworkHost::isHostname($host))->toBe(preg_match(OLD_HOSTNAME_PATTERN, $host) === 1);
})->with([
    'a.b', 'db-01.internal', 'postgres', 'A.B', 'xn--bcher-kva.example', '1a.b2',
    '-a.b', 'a-.b', 'a_b.c', 'a..b', '.a.b', 'a.b.', 'a b', '', 'a.-b', 'a.b-',
    'label-63' => str_repeat('a', 63).'.b',
    'label-64' => str_repeat('a', 64).'.b',
    'name-253' => str_repeat('a.', 126).'a',
    'name-254' => str_repeat('a.', 126).'ab',
    'umlaut' => 'bücher.example',
    'slash' => 'a/b',
    'colon' => 'a:b',
]);

test('a trailing newline is refused, which the old regex let through', function (): void {
    // `$` without /D matched before a final newline.
    expect(NetworkHost::isValid("db.internal\n"))->toBeFalse()
        ->and(preg_match(str_replace('$/D', '$/', OLD_HOSTNAME_PATTERN), "db.internal\n"))->toBe(1);
});
