<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\AbuseReportFormError;
use App\Models\PersonalAccessToken;
use App\Models\ProjectDomain;
use App\Models\User;
use App\Services\Abuse\AbuseReportRules;
use App\Services\ApiToken\ApiTokenAuthentication;
use App\Services\ApiToken\ApiTokenPolicy;
use App\Services\Auth\PendingTwoFactorLogin;
use App\Services\Auth\TwoFactorPolicy;
use App\Services\CustomDomain\Dns\DnsResolver;
use App\Services\CustomDomain\Dns\NetDnsResolver;
use App\Services\Database\DatabaseExportRules;
use App\Support\Abuse\AbuseReportFormRedirect;
use App\Support\Domains\ProjectDomainGenerator;
use App\Support\Scramble\TokenApiDocumentation;
use App\Support\Slug\ReservedSlug;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Types\MixedType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Custom domain checks (ADR-024): a new resolver per check, so its
        // zone cache never outlives one check. Tests bind a fake instance.
        $this->app->bind(DnsResolver::class, NetDnsResolver::class);

        // Komponen yang membutuhkan konfigurasi aplikasi
        $this->app->singleton(
            ReservedSlug::class,
            fn () => new ReservedSlug(
                config('sakala.project.reserved_slugs', [])
            )
        );

        $this->app->singleton(
            ProjectDomainGenerator::class,
            fn () => new ProjectDomainGenerator(
                config()->string('sakala.project.default_domain')
            )
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Mail goes through Markdown, and a registering stranger picks the name
        // in the greeting: their link syntax must stay text in someone's inbox.
        Markdown::withSecuredEncoding();

        Scramble::afterOpenApiGenerated(static function (OpenApi $openApi): OpenApi {
            $schema = $openApi->components->schemas['DeploymentEventResource'] ?? null;

            if ($schema?->type instanceof ObjectType) {
                $schema->type->properties['metadata'] = (new ObjectType)
                    ->additionalProperties(new MixedType)
                    ->nullable(true);
            }

            return $openApi;
        });

        // After the default document's transformers: the token API copies them.
        TokenApiDocumentation::register();

        Model::shouldBeStrict(! $this->app->isProduction());

        // Personal access tokens (api #130): this app's model, with the
        // workspace binding, and a fail-closed last check on every bearer
        // token (flag, workspace, expiry, membership).
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);
        Sanctum::authenticateAccessTokensUsing(static fn (mixed $token, bool $isValid): bool => app(ApiTokenAuthentication::class)($token, $isValid));

        // Guards every route under /api/v1/admin (routes/api/v1/admin.php),
        // after EnsureAdminHasTwoFactor.
        Gate::define('admin', static fn (User $user): bool => $user->isAdmin());

        Gate::define(
            'viewApiDocs',
            static fn (?Authenticatable $user = null): bool => (bool) config('scramble.enabled'),
        );

        RateLimiter::for('api', function (Request $request): Limit {
            $userId = $request->user()?->getAuthIdentifier();

            // Guests keep the tighter budget, so raising the limit for logged-in
            // console pages does not loosen anything on the public routes.
            return $userId !== null
                ? Limit::perMinute((int) config('sakala.rate_limits.api'))->by('user:'.$userId)
                : Limit::perMinute((int) config('sakala.rate_limits.api_guest'))->by('ip:'.$request->ip());
        });

        RateLimiter::for('login', function (Request $request): Limit {
            $email = $request->input('email');
            $normalizedEmail = is_string($email) ? mb_strtolower(trim($email), 'UTF-8') : 'invalid';
            $identifier = $normalizedEmail.'|'.(string) $request->ip();

            return Limit::perMinute((int) config('sakala.rate_limits.login'))
                ->by($identifier);
        });

        RateLimiter::for('register', function (Request $request): Limit {
            return Limit::perMinute((int) config('sakala.rate_limits.register', 5))
                ->by((string) $request->ip());
        });

        RateLimiter::for('email-verification', function (Request $request): Limit {
            $email = $request->input('email');
            $normalizedEmail = is_string($email) ? mb_strtolower(trim($email), 'UTF-8') : 'invalid';
            $identifier = $normalizedEmail.'|'.(string) $request->ip();

            return Limit::perMinute((int) config('sakala.rate_limits.email_verification', 5))
                ->by($identifier);
        });

        RateLimiter::for('password-reset', function (Request $request): Limit {
            $email = $request->input('email');
            $normalizedEmail = is_string($email) ? mb_strtolower(trim($email), 'UTF-8') : 'invalid';

            return Limit::perMinute((int) config('sakala.rate_limits.password_reset', 5))
                ->by($normalizedEmail.'|'.(string) $request->ip());
        });

        RateLimiter::for('account-security', function (Request $request): Limit {
            $identifier = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return Limit::perMinute((int) config('sakala.rate_limits.account_security', 5))
                ->by((string) $identifier);
        });

        // The second step of a login: per account, whatever the session or
        // address the codes come from, and per address across accounts. The
        // hourly budget per account is TwoFactorAttempts.
        RateLimiter::for('two-factor-challenge', function (Request $request): array {
            $policy = app(TwoFactorPolicy::class);
            $pending = $request->hasSession() ? app(PendingTwoFactorLogin::class)->find($request->session()) : null;
            $limits = [Limit::perMinute($policy->challengesPerMinutePerIp())->by('two-factor-challenge:ip:'.(string) $request->ip())];

            return $pending === null
                ? $limits
                : [Limit::perMinute($policy->challengesPerMinute())->by('two-factor-challenge:user:'.$pending->userId), ...$limits];
        });

        RateLimiter::for('two-factor-enrol', function (Request $request): Limit {
            $identifier = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return Limit::perMinute(app(TwoFactorPolicy::class)->enrolmentConfirmationsPerMinute())
                ->by('two-factor-enrol:'.(string) $identifier);
        });

        // Enrolling, renewing recovery codes, and turning two-factor
        // authentication off check no code and no password, only that one was
        // checked recently. Apart from `account-security`, so a refusal and
        // its retry leave that budget to `auth/confirm`.
        RateLimiter::for('two-factor-settings', function (Request $request): Limit {
            $identifier = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return Limit::perMinute(app(TwoFactorPolicy::class)->settingsChangesPerMinute())
                ->by('two-factor-settings:'.(string) $identifier);
        });

        RateLimiter::for('account-export', function (Request $request): Limit {
            $identifier = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return Limit::perHour((int) config('sakala.rate_limits.account_export', 3))
                ->by('account-export:'.(string) $identifier);
        });

        RateLimiter::for('workspace-invitations', function (Request $request): Limit {
            $identifier = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return Limit::perHour((int) config('sakala.rate_limits.workspace_invitations', 20))
                ->by('workspace-invitations:'.(string) $identifier);
        });

        // "Check now" of a custom domain (ADR-024) asks the domain's name
        // servers several questions, so it is limited per domain, whoever
        // asks, and per user across domains.
        RateLimiter::for('custom-domain-check', function (Request $request): array {
            $limit = (int) config('sakala.rate_limits.custom_domain_check', 6);
            $domain = $request->route('domain');
            $domainId = $domain instanceof ProjectDomain ? $domain->id : (is_string($domain) ? $domain : '');

            return [
                Limit::perMinute($limit)->by('custom-domain-check:domain:'.$domainId),
                Limit::perMinute($limit * 2)->by('custom-domain-check:user:'.(string) ($request->user()?->getAuthIdentifier() ?? $request->ip())),
            ];
        });

        // Joining a class through its link (ADR-026), per account. A token is
        // 256 random bits; this keeps anyone from trying tokens at volume.
        RateLimiter::for('classroom-join', function (Request $request): Limit {
            $identifier = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return Limit::perMinute((int) config('sakala.rate_limits.classroom_join', 10))
                ->by('classroom-join:'.(string) $identifier);
        });

        // Checking and importing CSV rosters and resending invitations
        // (ADR-026), per account. Invitation emails have their own daily
        // limits (ClassroomInviteThrottle).
        RateLimiter::for('classroom-roster', function (Request $request): Limit {
            $identifier = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return Limit::perMinute((int) config('sakala.rate_limits.classroom_roster', 10))
                ->by('classroom-roster:'.(string) $identifier);
        });

        // Reading a class link without a session (ADR-026), per IP. Higher than
        // the join limit: a whole class behind one campus NAT opens the link at
        // the same moment.
        RateLimiter::for('classroom-invite', function (Request $request): Limit {
            return Limit::perMinute((int) config('sakala.rate_limits.classroom_invite', 60))
                ->by('classroom-invite:'.(string) $request->ip());
        });

        // Campus verification (ADR-025): requesting, confirming, and releasing,
        // per user. Code emails have their own limits (CampusCodeThrottle), and
        // each code allows 5 attempts.
        RateLimiter::for('campus-verification', function (Request $request): Limit {
            $identifier = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return Limit::perMinute((int) config('sakala.rate_limits.campus_verification', 10))
                ->by('campus-verification:'.(string) $identifier);
        });

        // Runtime log search, per user: each search scans up to 7 days of one
        // project's lines.
        RateLimiter::for('log-search', function (Request $request): Limit {
            $identifier = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return Limit::perMinute((int) config('sakala.rate_limits.log_search', 30))
                ->by('log-search:'.(string) $identifier);
        });

        // Creating and regenerating personal access tokens, per account: each
        // is a new credential and a notification (api #130).
        RateLimiter::for('api-token-create', function (Request $request): Limit {
            $identifier = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return Limit::perHour(app(ApiTokenPolicy::class)->createPerHour())
                ->by('api-token-create:'.(string) $identifier);
        });

        // The token API (/api/token/v1, api #130), per personal access token:
        // every request, then writes (deploy, rollback, cancel, variables) on
        // top. Applied after authentication, so the key is always a token; a
        // request without one never gets this far (EnsurePersonalAccessToken).
        RateLimiter::for('token-api', static fn (Request $request): Limit => Limit::perMinute(app(ApiTokenPolicy::class)->requestsPerMinute())
            ->by('token-api:'.self::accessTokenKey($request)));

        RateLimiter::for('token-api-write', static fn (Request $request): Limit => Limit::perMinute(app(ApiTokenPolicy::class)->writesPerMinute())
            ->by('token-api-write:'.self::accessTokenKey($request)));

        RateLimiter::for('inspection', function (Request $request): Limit {
            $identifier = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return Limit::perMinute((int) config('sakala.rate_limits.inspection', 5))
                ->by((string) $identifier);
        });

        // Sakala Edge instances, before authentication: per address, so a
        // flood of bad tokens is limited as well.
        RateLimiter::for('edge', function (Request $request): Limit {
            return Limit::perMinute((int) config('sakala.rate_limits.edge'))
                ->by('edge:'.(string) $request->ip());
        });

        RateLimiter::for('oauth', function (Request $request): Limit {
            return Limit::perMinute((int) config('sakala.rate_limits.oauth'))
                ->by((string) $request->ip());
        });

        // Anonymous: visitors of a sleeping project. Per IP and slug, so one
        // visitor cannot exhaust the budget of other projects.
        RateLimiter::for('project-wake', function (Request $request): Limit {
            $slug = $request->route('slug');

            return Limit::perMinute((int) config('sakala.rate_limits.project_wake', 6))
                ->by('project-wake:'.(string) $request->ip().'|'.(is_string($slug) ? $slug : ''));
        });

        // Anonymous: the button after an email link, per IP. A class that
        // registers together shares one campus NAT.
        RateLimiter::for('email-link', function (Request $request): Limit {
            return Limit::perMinute((int) config('sakala.rate_limits.email_link', 60))
                ->by('email-link:'.(string) $request->ip());
        });

        // Anonymous: the signed unsubscribe link in alert emails, per IP.
        RateLimiter::for('notification-unsubscribe', function (Request $request): Limit {
            return Limit::perMinute((int) config('sakala.rate_limits.notification_unsubscribe', 10))
                ->by('notification-unsubscribe:'.(string) $request->ip());
        });

        // Anonymous: the abuse report form on the public site, per IP. It is a
        // plain form post, so a refusal sends the browser back to the form.
        RateLimiter::for('abuse-report', function (Request $request): Limit {
            return Limit::perHour((int) config('sakala.rate_limits.abuse_report', AbuseReportRules::DEFAULT_REPORTS_PER_HOUR))
                ->by('abuse-report:'.(string) $request->ip())
                ->response(static fn (Request $request): RedirectResponse => AbuseReportFormRedirect::refused($request, AbuseReportFormError::RateLimited));
        });

        RateLimiter::for('suspension-appeal', function (Request $request): Limit {
            return Limit::perHour((int) config('sakala.rate_limits.suspension_appeal', AbuseReportRules::DEFAULT_APPEALS_PER_HOUR))
                ->by('suspension-appeal:'.(string) ($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });

        RateLimiter::for('database-export', function (Request $request): Limit {
            return Limit::perHour(max(1, (int) config('sakala.rate_limits.database_export', DatabaseExportRules::DEFAULT_REQUESTS_PER_HOUR)))
                ->by('database-export:'.(string) ($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });

        RateLimiter::for('database-export-link', function (Request $request): Limit {
            return Limit::perHour(max(1, (int) config('sakala.rate_limits.database_export_link', DatabaseExportRules::DEFAULT_LINKS_PER_HOUR)))
                ->by('database-export-link:'.(string) ($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });

        RateLimiter::for('feedback', function (Request $request): Limit {
            $identifier = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return Limit::perMinute((int) config('sakala.rate_limits.feedback', 5))
                ->by((string) $identifier);
        });
    }

    /** The personal access token of the request, for per-token rate limits; the client address when there is none. */
    private static function accessTokenKey(Request $request): string
    {
        $token = $request->user()?->currentAccessToken();

        return $token instanceof PersonalAccessToken ? 'token:'.$token->getKey() : 'ip:'.(string) $request->ip();
    }
}
