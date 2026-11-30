<?php

declare(strict_types=1);

namespace App\Services\Institution;

use RuntimeException;

/**
 * The 6-digit code that proves a mailbox (ADR-025). Only its HMAC-SHA256,
 * keyed with the application key, is stored; checking compares in constant
 * time. The same key hashes the address of a revoked claim.
 */
final class CampusVerificationCode
{
    public function generate(): string
    {
        $max = 10 ** CampusVerificationPolicy::CODE_DIGITS - 1;

        return str_pad((string) random_int(0, $max), CampusVerificationPolicy::CODE_DIGITS, '0', STR_PAD_LEFT);
    }

    public function hash(string $code): string
    {
        return hash_hmac('sha256', $code, $this->key());
    }

    /**
     * HMAC-SHA256 of a canonical address, for remembering a revoked address
     * per account without storing it.
     */
    public function emailHash(string $canonical): string
    {
        return hash_hmac('sha256', 'campus-email:'.$canonical, $this->key());
    }

    public function matches(string $code, ?string $hash): bool
    {
        // Hashes anyway when there is nothing to compare, so a claim without a
        // code takes as long to refuse as a wrong code.
        $candidate = $this->hash($code);

        return $hash !== null && hash_equals($hash, $candidate);
    }

    private function key(): string
    {
        $key = (string) config('app.key');

        if ($key === '') {
            throw new RuntimeException('APP_KEY is not set.');
        }

        return $key;
    }
}
