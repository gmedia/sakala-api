<?php

declare(strict_types=1);

use App\Support\Abuse\ReportedUrl;

test('reads an address as a browser does', function (string $input, string $host): void {
    expect(ReportedUrl::parse($input)?->host)->toBe($host);
})->with([
    ['https://Contoh.Sakala.app/a?b#c', 'contoh.sakala.app'],
    ['contoh.sakala.app/a', 'contoh.sakala.app'],
    ['  http://contoh.sakala.app.  ', 'contoh.sakala.app'],
    'user info is not the host' => ['https://bank.example@contoh.sakala.app/', 'contoh.sakala.app'],
    'a backslash is a slash' => ['https://contoh.sakala.app\@bank.example', 'contoh.sakala.app'],
    'another address in the query' => ['toko.sakala.app/go?to=https://evil.example', 'toko.sakala.app'],
    'international name' => ['https://bücher.example', 'xn--bcher-kva.example'],
    'number as an address' => ['http://2130706433/', '127.0.0.1'],
]);

test('refuses what is not a web address', function (string $input): void {
    expect(ReportedUrl::parse($input))->toBeNull();
})->with(['', 'javascript:alert(1)', 'data:text/html,x', 'ftp://contoh.example', 'https://', 'http://a b', 'https://'.str_repeat('a.', 200).'example', 'https://contoh.example/'.str_repeat('a', 2048)]);
