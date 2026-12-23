<?php

declare(strict_types=1);

namespace App\Services\Abuse;

use App\Enums\TurnstileOutcome;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Ramsey\Uuid\Uuid;

/**
 * Asks Cloudflare whether a Turnstile token is good. A token works once, but
 * the same token with the same `idempotency_key` gets the same answer, so a
 * double click on the form does not fail the second request. The visitor's
 * address is not sent along (`remoteip` is optional).
 */
final class TurnstileVerifier
{
    private const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    private const CONNECT_TIMEOUT_SECONDS = 2;

    private const TIMEOUT_SECONDS = 5;

    /** Error codes about the visitor's token; every other code is a problem on our side or Cloudflare's. */
    private const TOKEN_ERRORS = ['missing-input-response', 'invalid-input-response', 'timeout-or-duplicate'];

    public function verify(string $token): TurnstileOutcome
    {
        $secret = config('services.turnstile.secret');

        if (! is_string($secret) || $secret === '') {
            Log::error('An abuse report was refused: TURNSTILE_SECRET_KEY is not set.');

            return TurnstileOutcome::Unavailable;
        }

        try {
            $response = Http::asForm()
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::TIMEOUT_SECONDS)
                ->post(self::VERIFY_URL, [
                    'secret' => $secret,
                    'response' => $token,
                    'idempotency_key' => Uuid::uuid5(Uuid::NAMESPACE_URL, $token)->toString(),
                ]);
        } catch (ConnectionException) {
            Log::error('An abuse report was refused: Turnstile did not answer.');

            return TurnstileOutcome::Unavailable;
        }

        if ($response->json('success') === true) {
            return TurnstileOutcome::Passed;
        }

        $errors = array_values(array_filter((array) $response->json('error-codes'), is_string(...)));

        if ($errors !== [] && array_diff($errors, self::TOKEN_ERRORS) === []) {
            return TurnstileOutcome::Refused;
        }

        Log::error('An abuse report was refused: Turnstile could not check it.', ['status' => $response->status(), 'error_codes' => $errors]);

        return TurnstileOutcome::Unavailable;
    }
}
