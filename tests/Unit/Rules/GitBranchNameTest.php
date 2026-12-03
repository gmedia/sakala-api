<?php

declare(strict_types=1);

use App\Rules\GitBranchName;

// The cases of `git check-ref-format --branch`, plus a leading `-`, which `git branch` refuses.

test('accepts the branch names GitHub creates', function (string $branch): void {
    expect(GitBranchName::isValid($branch))->toBeTrue();
})->with([
    'main' => ['main'],
    'nested' => ['feature/login'],
    'release with dots' => ['release/v1.0'],
    'dashes and underscores' => ['fix_bug-12'],
    'at sign inside' => ['user@host'],
    'unicode' => ['fitur/beranda-baru-ü'],
    'longest' => [str_repeat('a', GitBranchName::MAX_LENGTH)],
]);

test('refuses names Git refuses, including path traversal', function (mixed $branch): void {
    expect(GitBranchName::isValid($branch))->toBeFalse();
})->with([
    'parent segment' => ['a/../b'],
    'double dot' => ['a..b'],
    'only a parent' => ['..'],
    'current segment' => ['a/./b'],
    'component starting with a dot' => ['a/.hidden'],
    'starting with a dot' => ['.hidden'],
    'component ending in .lock' => ['a.lock/b'],
    'ending in .lock' => ['main.lock'],
    'double slash' => ['a//b'],
    'leading slash' => ['/main'],
    'trailing slash' => ['main/'],
    'trailing dot' => ['main.'],
    'leading dash' => ['-main'],
    'at brace' => ['a@{1}'],
    'lone at' => ['@'],
    'space' => ['my branch'],
    'control character' => ["main\t"],
    'tilde' => ['main~1'],
    'caret' => ['main^'],
    'colon' => ['a:b'],
    'question mark' => ['a?b'],
    'asterisk' => ['a*b'],
    'bracket' => ['a[b'],
    'backslash' => ['a\\b'],
    'too long' => [str_repeat('a', GitBranchName::MAX_LENGTH + 1)],
    'empty' => [''],
    'not a string' => [123],
]);
