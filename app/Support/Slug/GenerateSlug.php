<?php

declare(strict_types=1);

namespace App\Support\Slug;

use Illuminate\Support\Str;

/**
 * A project slug is the first label of its default domain, so it must be a
 * valid DNS label (RFC 1123): at most 63 characters, letters, digits, and
 * hyphens, never starting or ending with a hyphen.
 */
class GenerateSlug
{
    /** RFC 1035 section 2.3.4: a label holds at most 63 octets. */
    public const MAX_LENGTH = 63;

    /** What every slug this class returns matches. */
    public const DNS_LABEL_PATTERN = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/';

    public function fromString(string $name): string
    {
        // Str::slug never starts or ends with a hyphen; cutting it can.
        $slug = Str::slug($name);

        // Fallback untuk karakter Unicode
        if (empty($slug)) {
            $slug = 'project-'.Str::lower(Str::random(6));
        }

        return $this->truncate($slug, self::MAX_LENGTH);
    }

    /**
     * At most $length characters of a slug, without the hyphen a cut can
     * leave at the end (`aaa-b` cut to 4 is `aaa`, not `aaa-`).
     */
    public function truncate(string $slug, int $length): string
    {
        return rtrim(Str::limit($slug, $length, ''), '-');
    }
}
