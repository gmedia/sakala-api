<?php

declare(strict_types=1);

namespace App\Services\Learn;

use App\Data\Learn\AssignmentCheckResultData;
use App\Enums\AssignmentCheckResult;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * Makes one assignment check request (ADR-026, decision 8): a GET with a
 * short connect timeout and a limit on the WHOLE transfer, redirects NOT
 * followed (a 3xx is the result), and the body never downloaded.
 *
 * The request goes through Guzzle's cURL handler on purpose. Guzzle's
 * stream handler (what `stream => true` selects) only limits the wait for
 * each read, so a server dripping one header line every few seconds kept a
 * check running for minutes (review of PR #234). cURL's `timeout` is
 * CURLOPT_TIMEOUT_MS, a limit on the whole transfer. The status is taken in
 * `on_headers`, which then aborts the transfer, so no body byte is stored.
 * Only AssignmentCheckUrl builds the URL it is given.
 */
final class AssignmentCheckRunner
{
    private const NANOSECONDS_PER_MILLISECOND = 1_000_000;

    private const SUCCESS_MIN = 200;

    private const SUCCESS_MAX = 299;

    /**
     * @param  float  $timeoutSeconds  The whole request, AssignmentRules::CHECK_TIMEOUT_SECONDS outside tests.
     * @param  float  $connectTimeoutSeconds  Connecting, AssignmentRules::CHECK_CONNECT_TIMEOUT_SECONDS outside tests.
     */
    public function __construct(
        private readonly float $timeoutSeconds = AssignmentRules::CHECK_TIMEOUT_SECONDS,
        private readonly float $connectTimeoutSeconds = AssignmentRules::CHECK_CONNECT_TIMEOUT_SECONDS,
    ) {}

    public function run(string $url): AssignmentCheckResultData
    {
        $started = hrtime(true);
        $status = null;

        try {
            $response = Http::setHandler(new CurlHandler)
                ->withOptions([
                    'allow_redirects' => false,
                    'on_headers' => static function (ResponseInterface $headers) use (&$status): void {
                        $status = $headers->getStatusCode();

                        // Stops cURL before the body: Guzzle aborts the transfer when this throws.
                        throw new RuntimeException('Assignment check: status received, body not read.');
                    },
                ])
                ->withUserAgent(AssignmentRules::CHECK_USER_AGENT)
                ->connectTimeout($this->connectTimeoutSeconds)
                ->timeout($this->timeoutSeconds)
                ->get($url);

            // A faked response (tests) never runs on_headers.
            $status ??= $response->status();
            $response->toPsrResponse()->getBody()->close();
        } catch (HttpClientException|TransferException) {
            // Either the abort above (status known), or refused, timed out,
            // no DNS answer, or a TLS failure (no status).
        }

        if ($status === null) {
            return new AssignmentCheckResultData(AssignmentCheckResult::Unreachable, null, $this->elapsedSince($started));
        }

        return new AssignmentCheckResultData(
            $status >= self::SUCCESS_MIN && $status <= self::SUCCESS_MAX ? AssignmentCheckResult::Passed : AssignmentCheckResult::Failed,
            $status,
            $this->elapsedSince($started),
        );
    }

    private function elapsedSince(int|float $started): int
    {
        return intdiv((int) (hrtime(true) - $started), self::NANOSECONDS_PER_MILLISECOND);
    }
}
