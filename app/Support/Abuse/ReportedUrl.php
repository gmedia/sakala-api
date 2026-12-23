<?php

declare(strict_types=1);

namespace App\Support\Abuse;

use App\Services\Abuse\AbuseReportRules;
use Uri\WhatWg\Url;

/**
 * The address someone reported, read the way browsers read it (WHATWG URL,
 * built into PHP), so `https://a.example\@b.example` names the host a visitor
 * would really reach. Only http and https. It is only ever kept and shown as
 * text: nothing in the API requests it.
 */
final readonly class ReportedUrl
{
    /** Longest DNS name. */
    private const MAX_HOST_LENGTH = 253;

    /** At the start only: a path or query may hold another address. */
    private const SCHEME = '#^[a-z][a-z0-9+.-]*://#i';

    private function __construct(
        /** Normalized and ASCII only. */
        public string $url,
        /** Lowercase ASCII, without a trailing dot. */
        public string $host,
    ) {}

    /** Null when it is not a web address. One without a scheme counts as https. */
    public static function parse(string $input): ?self
    {
        $input = trim($input);

        if ($input === '' || mb_strlen($input) > AbuseReportRules::MAX_URL_LENGTH) {
            return null;
        }

        $url = Url::parse(preg_match(self::SCHEME, $input) === 1 ? $input : 'https://'.$input);

        if ($url === null || ! in_array($url->getScheme(), ['http', 'https'], true)) {
            return null;
        }

        $host = rtrim((string) $url->getAsciiHost(), '.');

        return $host === '' || strlen($host) > self::MAX_HOST_LENGTH ? null : new self($url->toAsciiString(), $host);
    }
}
