<?php

declare(strict_types=1);

namespace App\Services\Learn;

use App\Data\Learn\AssignmentCheckResultData;
use App\Enums\AssignmentCheckResult;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Http;

/**
 * Makes one assignment check request (ADR-026, decision 8): a GET with a
 * short connect timeout and AssignmentRules::CHECK_TIMEOUT_SECONDS in total,
 * redirects NOT followed (a 3xx is the result), and the body never read: the
 * response is streamed and its body closed as soon as the status is known.
 * Only AssignmentCheckUrl builds the URL it is given.
 */
final class AssignmentCheckRunner
{
    private const NANOSECONDS_PER_MILLISECOND = 1_000_000;

    private const SUCCESS_MIN = 200;

    private const SUCCESS_MAX = 299;

    public function run(string $url): AssignmentCheckResultData
    {
        $started = hrtime(true);

        try {
            $response = Http::withOptions([
                'allow_redirects' => false,
                'stream' => true,
            ])
                ->withUserAgent(AssignmentRules::CHECK_USER_AGENT)
                ->connectTimeout(AssignmentRules::CHECK_CONNECT_TIMEOUT_SECONDS)
                ->timeout(AssignmentRules::CHECK_TIMEOUT_SECONDS)
                ->get($url);
        } catch (HttpClientException|TransferException) {
            // Refused, timed out, no DNS answer, or a TLS failure: no status to report.
            return new AssignmentCheckResultData(AssignmentCheckResult::Unreachable, null, $this->elapsedSince($started));
        }

        $status = $response->status();
        $response->toPsrResponse()->getBody()->close();

        return new AssignmentCheckResultData(
            $status >= self::SUCCESS_MIN && $status <= self::SUCCESS_MAX ? AssignmentCheckResult::Passed : AssignmentCheckResult::Failed,
            $status,
            $this->elapsedSince($started),
        );
    }

    private function elapsedSince(int|float $started): int
    {
        return (int) intdiv((int) (hrtime(true) - $started), self::NANOSECONDS_PER_MILLISECOND);
    }
}
