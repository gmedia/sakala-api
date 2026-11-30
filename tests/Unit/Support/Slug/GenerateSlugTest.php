<?php

declare(strict_types=1);

use App\Support\Slug\GenerateSlug;

$generator = app(GenerateSlug::class);

it('Generate slug standar', function () use ($generator) {
    $name = 'My Project Name';
    $slug = $generator->fromString($name);
    expect($slug)->toBe('my-project-name');
});

it('Generate slug dengan karakter spesial', function () use ($generator) {
    $name = 'My_Project_Name';
    $slug = $generator->fromString($name);
    expect($slug)->toBe('my-project-name');
});

it('Generate slug dengan banyak spasi', function () use ($generator) {
    $name = 'My   Project   Name';
    $slug = $generator->fromString($name);
    expect($slug)->toBe('my-project-name');
});

it('Generate slug dengan fallback untuk string kosong', function () use ($generator) {
    $slug = $generator->fromString('');
    expect($slug)
        ->toStartWith('project-')
        ->and(strlen($slug))
        ->toBeGreaterThan(strlen('project-'));
});

it('Generate slug dengan emoji', function () use ($generator) {
    $name = 'My Project 🚀';
    $slug = $generator->fromString($name);
    expect($slug)->toBe('my-project');
});

it('limits slug hingga 63 characters', function () use ($generator) {
    $name = str_repeat('a', 100);
    $slug = $generator->fromString($name);
    expect($slug)
        ->toHaveLength(63)
        ->toBe(str_repeat('a', 63));
});

it('never ends a slug with a hyphen when the cut falls on one', function () use ($generator) {
    // 62 letters, a space, and "b": Str::slug gives 64 characters, and the
    // 63rd is the hyphen. `<slug>.sakala.app` would not be a valid host.
    $slug = $generator->fromString(str_repeat('a', 62).' b');

    expect($slug)->toBe(str_repeat('a', 62))
        ->and($slug)->toMatch(GenerateSlug::DNS_LABEL_PATTERN);
});

it('returns a valid DNS label for long names cut at every position', function () use ($generator) {
    foreach (range(1, 70) as $length) {
        $name = str_repeat('a', $length).' '.str_repeat('b', 70 - $length);

        expect($generator->fromString($name))
            ->toMatch(GenerateSlug::DNS_LABEL_PATTERN)
            ->and(strlen($generator->fromString($name)))->toBeLessThanOrEqual(GenerateSlug::MAX_LENGTH);
    }
});

it('truncates without leaving a trailing hyphen', function () use ($generator) {
    expect($generator->truncate('aaa-b', 4))->toBe('aaa')
        ->and($generator->truncate('aaa-b', 5))->toBe('aaa-b')
        ->and($generator->truncate('aaa--', 10))->toBe('aaa');
});
