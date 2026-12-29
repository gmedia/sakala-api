<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A branch name Git accepts (`git check-ref-format --branch`), at most
 * MAX_LENGTH characters: no component starts with `.` or ends with `.lock`,
 * no `..`, `//`, or `@{`, not `@` alone, no leading `/` or `-`, no trailing
 * `/` or `.`, and none of space, control characters, `~ ^ : ? * [ \`.
 * GitHub only creates names like these, so a real branch always passes; the
 * rule keeps a typed one from becoming path segments such as `..` when the
 * name goes into a GitHub URL path. Whether the branch exists is not decided
 * here but where its head is read (GithubBranchService::getBranchCommit()).
 */
final class GitBranchName implements ValidationRule
{
    public const MAX_LENGTH = 255;

    public const PATTERN = '#^(?![/.-])(?!@$)(?!.*(?:\.\.|//|@\{|/\.|\.lock(?:/|$)|[/.]$))[^\x00-\x20\x7F~^:?*\[\\\\]{1,'.self::MAX_LENGTH.'}$#';

    public static function isValid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::PATTERN, $value) === 1;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::isValid($value)) {
            $fail('Nama branch tidak sah untuk Git. Periksa lagi nama branch-nya, misalnya main atau feature/login.');
        }
    }
}
