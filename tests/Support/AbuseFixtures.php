<?php

declare(strict_types=1);

use App\Models\AbuseReport;
use Illuminate\Support\Facades\Http;

const TURNSTILE_VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

/** Where the public form sends people back to in these tests. */
const ABUSE_LANDING_URL = 'https://landing.example.test';

/** Abuse reports switched on, with a Turnstile secret and emails. */
function enableAbuseReports(bool $enabled = true): void
{
    config([
        'sakala.abuse_reports.enabled' => $enabled,
        'sakala.landing_url' => ABUSE_LANDING_URL,
        'sakala.project.default_domain' => 'sakala.app',
        'sakala.contact.abuse_email' => 'abuse@sakala.test',
        'sakala.email_delivery_enabled' => true,
        'services.turnstile.secret' => 'turnstile-secret',
    ]);
}

/**
 * Cloudflare's answer to every token.
 *
 * @param  list<string>  $errors
 */
function fakeTurnstile(bool $passes = true, array $errors = [], int $status = 200): void
{
    Http::preventStrayRequests();
    Http::fake([TURNSTILE_VERIFY_URL => Http::response(['success' => $passes, 'error-codes' => $errors], $status)]);
}

function abuseReportUrl(AbuseReport $report, string $suffix = ''): string
{
    return "/api/v1/admin/abuse-reports/{$report->id}{$suffix}";
}
