<?php

declare(strict_types=1);

namespace App\Support\Learn;

/**
 * The path an assignment check requests (ADR-026, design section 12). The
 * check is a request the API makes, so the path is an SSRF surface: the host
 * always comes from the project (AssignmentCheckUrl) and the path may only
 * name a place on that host.
 *
 * Accepted: an absolute path, `/` up to MAX_LENGTH characters of ASCII
 * letters, digits, and `-._~!$&'()*+,;=:/`, with percent-encoding of other
 * bytes. Refused:
 *
 * - anything not starting with exactly one `/` (`//host` would be a host);
 * - a scheme, `@` (credentials), `\`, spaces, control characters, `?` (no
 *   query string: a health path does not need one, and refusing it keeps
 *   the rule short), and `#` (fragment);
 * - an empty segment (`//` anywhere) and a `.` or `..` segment;
 * - the same characters percent-encoded (`%2e`, `%2f`, `%5c`, `%00`, `%20`,
 *   `%40`, `%3f`, `%23`), and `%25`, so nothing is decoded twice into one of
 *   them; and a `%` not followed by two hex digits.
 *
 * Not a library: no URI parser has a rule for "a path that stays on its
 * host"; league/uri (through Laravel's Uri) re-checks the assembled URL in
 * AssignmentCheckUrl.
 */
final class AssignmentCheckPath
{
    public const DEFAULT = '/';

    public const MAX_LENGTH = 200;

    /** RFC 3986 unreserved, the sub-delims, `:`, `/`, and `%`; no `@`, `?`, `#`, `\`, or whitespace. */
    private const ALLOWED_CHARACTERS = "~^[A-Za-z0-9\\-._\\~!$&'()*+,;=:/%]+$~";

    private const PERCENT_ESCAPE = '/%(?![0-9A-Fa-f]{2})/';

    /** Refused once decoded: control characters, space, and what would change the URL's meaning. */
    private const FORBIDDEN_DECODED = '~[\x00-\x20\x7F\\\\@?#%]~';

    private const DOT_SEGMENTS = ['.', '..'];

    public static function isValid(string $path): bool
    {
        if ($path === '' || strlen($path) > self::MAX_LENGTH) {
            return false;
        }

        if (! str_starts_with($path, '/') || str_contains($path, '//')) {
            return false;
        }

        if (preg_match(self::ALLOWED_CHARACTERS, $path) !== 1 || preg_match(self::PERCENT_ESCAPE, $path) === 1) {
            return false;
        }

        $decoded = rawurldecode($path);

        // An encoded slash would split a segment differently on the server.
        if (substr_count($decoded, '/') !== substr_count($path, '/') || preg_match(self::FORBIDDEN_DECODED, $decoded) === 1) {
            return false;
        }

        foreach (explode('/', $decoded) as $segment) {
            if (in_array($segment, self::DOT_SEGMENTS, true)) {
                return false;
            }
        }

        return true;
    }
}
