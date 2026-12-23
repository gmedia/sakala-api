<?php

declare(strict_types=1);

namespace App\Support\Abuse;

/**
 * The number a reporter gets back and can quote in an email. Random, so it
 * says nothing about how many reports there are, and nothing public answers
 * for it. No 0, 1, I, L, or O, which people mix up.
 */
final class AbuseReference
{
    private const PREFIX = 'LP-';

    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    private const RANDOM_LENGTH = 10;

    public static function generate(): string
    {
        $random = '';

        for ($i = 0; $i < self::RANDOM_LENGTH; $i++) {
            $random .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return self::PREFIX.$random;
    }
}
