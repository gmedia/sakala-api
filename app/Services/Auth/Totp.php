<?php

declare(strict_types=1);

namespace App\Services\Auth;

use PragmaRX\Google2FA\Google2FA;
use SensitiveParameter;

/**
 * RFC 6238 codes (SHA-1, 6 digits, 30 seconds), the only profile every
 * authenticator app supports. The algorithm is pragmarx/google2fa's.
 */
final class Totp
{
    public const int DIGITS = 6;

    public const int STEP_SECONDS = 30;

    /** 160 bits, the length RFC 4226 recommends. */
    private const int SECRET_LENGTH = 32;

    /** Steps before and after the current one that are accepted, for clock drift. */
    private const int WINDOW = 1;

    public function __construct(
        private readonly Google2FA $engine,
    ) {}

    public function generateSecret(): string
    {
        return $this->engine->generateSecretKey(self::SECRET_LENGTH);
    }

    /** The `otpauth://` address an authenticator app reads from a QR code. */
    public function uri(#[SensitiveParameter] string $secret, string $accountName): string
    {
        return $this->engine->getQRCodeUrl(TwoFactorPolicy::ISSUER, $accountName, $secret);
    }

    /**
     * The time step the code belongs to, or null when it is wrong, outside the
     * window, or not newer than `$lastUsedStep`.
     */
    public function matchingStep(#[SensitiveParameter] string $secret, #[SensitiveParameter] string $code, ?int $lastUsedStep = null): ?int
    {
        // An old step of 0 instead of null: with null the library answers
        // `true` without saying which step matched.
        $step = $this->engine->verifyKeyNewer(
            $secret,
            $code,
            $lastUsedStep ?? 0,
            self::WINDOW,
            intdiv(now()->getTimestamp(), self::STEP_SECONDS),
        );

        return is_int($step) ? $step : null;
    }
}
