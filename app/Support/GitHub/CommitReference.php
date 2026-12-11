<?php

declare(strict_types=1);

namespace App\Support\GitHub;

/**
 * A commit a member names for a deployment (`commit_sha`): a Git SHA-1 in
 * hexadecimal, full or abbreviated to at least the length GitHub shows. The
 * API resolves it to the full SHA before the agent sees it, because the agent
 * only fetches a complete 40-character SHA.
 */
final class CommitReference
{
    /** The shortest abbreviation accepted, the length GitHub and `git log --oneline` show. */
    public const MIN_LENGTH = 7;

    /** A complete SHA-1, the only form the agent fetches. */
    public const FULL_LENGTH = 40;

    /** The validation rule's pattern, in lowercase: the request lowercases its input first. */
    public const PATTERN = '/^[0-9a-f]{'.self::MIN_LENGTH.','.self::FULL_LENGTH.'}$/';

    public static function normalize(string $commit): string
    {
        return strtolower(trim($commit));
    }

    /** Whether `$sha` (a full SHA) is the commit `$reference` names. */
    public static function matches(string $reference, ?string $sha): bool
    {
        return $sha !== null && str_starts_with(strtolower($sha), self::normalize($reference));
    }
}
