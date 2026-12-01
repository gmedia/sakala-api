<?php

declare(strict_types=1);

use App\Models\Project;
use App\Support\Domains\ProjectDomainGenerator;
use App\Support\Learn\AssignmentCheckPath;
use App\Support\Learn\AssignmentCheckUrl;

// The check path is an SSRF surface (ADR-026, design section 12): the host
// always comes from the project, and the path may only name a place on it.

test('a path that stays on the project host is accepted', function (string $path): void {
    expect(AssignmentCheckPath::isValid($path))->toBeTrue();
})->with([
    'root' => '/',
    'health' => '/health',
    'nested' => '/api/v1/status',
    'well-known' => '/.well-known/health',
    'unreserved characters' => '/a-b_c~d.e',
    'sub-delims and colon' => "/a;b=c,d:e!f\$g&h'i(j)k*l+m",
    'encoded non-ASCII' => '/caf%C3%A9',
    'encoded letter' => '/%41bc',
    'trailing slash' => '/health/',
    'longest' => '/'.str_repeat('a', 199),
]);

test('a dangerous path is refused', function (string $path): void {
    expect(AssignmentCheckPath::isValid($path))->toBeFalse();
})->with([
    'empty' => '',
    'relative' => 'health',
    'protocol-relative host' => '//evil.example/x',
    'scheme' => 'http://evil.example/',
    'scheme after slash' => '/http://evil.example',
    'credentials' => '/@evil.example',
    'at sign inside' => '/user@host',
    'backslash' => '/\\evil.example',
    'space' => '/a b',
    'tab' => "/a\tb",
    'line feed' => "/a\nb",
    'NUL' => "/a\0b",
    'DEL' => "/a\x7Fb",
    'query string' => '/health?x=1',
    'fragment' => '/health#top',
    'empty segment' => '/a//b',
    'dot segment' => '/.',
    'dot-dot segment' => '/..',
    'dot-dot in the middle' => '/a/../b',
    'encoded dot-dot' => '/%2e%2e/admin',
    'encoded dot-dot, upper case' => '/%2E%2E',
    'half-encoded dot-dot' => '/.%2e',
    'encoded slash' => '/a%2fb',
    'encoded backslash' => '/a%5cb',
    'encoded NUL' => '/a%00',
    'encoded space' => '/a%20b',
    'encoded at sign' => '/a%40b',
    'encoded question mark' => '/a%3fb',
    'encoded hash' => '/a%23b',
    'double-encoded dot' => '/%252e%252e',
    'broken escape' => '/%zz',
    'lone percent' => '/100%',
    'non-ASCII raw' => '/café',
    'angle brackets' => '/<script>',
    'quote' => '/a"b',
    'too long' => '/'.str_repeat('a', 200),
]);

test('the check URL is the project platform address plus the path, whatever the stored domain says', function (): void {
    config(['sakala.project.url_scheme' => 'https', 'sakala.project.url_port' => null]);
    $project = new Project(['slug' => 'profil-ani', 'default_domain' => 'evil.example']);
    $urls = new AssignmentCheckUrl(new ProjectDomainGenerator('sakala.app'));

    expect($urls->for($project, '/health'))->toBe('https://profil-ani.sakala.app/health')
        ->and(fn () => $urls->for($project, '//evil.example'))->toThrow(LogicException::class);

    config(['sakala.project.url_scheme' => 'http', 'sakala.project.url_port' => '8080']);
    expect($urls->for($project, '/'))->toBe('http://profil-ani.sakala.app:8080/');
});

test('a slug that would move the host is refused after the URL is assembled', function (): void {
    config(['sakala.project.url_scheme' => 'https', 'sakala.project.url_port' => null]);
    $urls = new AssignmentCheckUrl(new ProjectDomainGenerator('sakala.app'));

    expect(fn () => $urls->for(new Project(['slug' => 'evil.example/x?']), '/'))->toThrow(LogicException::class)
        ->and(fn () => $urls->for(new Project(['slug' => 'a@evil.example#']), '/'))->toThrow(LogicException::class);
});
