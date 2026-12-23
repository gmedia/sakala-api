<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Runtime\RuntimeFeatures;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers 404 for the endpoints of an ADR-022 to ADR-026 feature, or of
 * runtime log search, uptime alerts, usage metering, or abuse reports,
 * while it is off (RuntimeFeatures), as if they did not exist, so an
 * installation that has not turned it on behaves exactly as before. The
 * parameter is RuntimeFeatures::WORKERS, RuntimeFeatures::SCHEDULES,
 * RuntimeFeatures::VALKEY, RuntimeFeatures::CUSTOM_DOMAINS,
 * RuntimeFeatures::CAMPUS_VERIFICATION, RuntimeFeatures::LEARN,
 * RuntimeFeatures::RUNTIME_LOG_SEARCH, RuntimeFeatures::UPTIME,
 * RuntimeFeatures::API_TOKENS, RuntimeFeatures::TWO_FACTOR,
 * RuntimeFeatures::USAGE_METERING, or RuntimeFeatures::ABUSE_REPORTS.
 */
final class EnsureRuntimeFeatureEnabled
{
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        abort_unless(RuntimeFeatures::enabled($feature), Response::HTTP_NOT_FOUND);

        return $next($request);
    }
}
