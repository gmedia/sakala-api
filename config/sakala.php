<?php

declare(strict_types=1);

use App\Actions\Edge\EvaluateEdgeHealthAction;
use App\Services\Abuse\AbuseReportRules;
use App\Services\Abuse\DetectorRules;
use App\Services\ApiToken\ApiTokenPolicy;
use App\Services\Bucket\BucketQuotaPolicy;
use App\Services\CustomDomain\CustomDomainPolicy;
use App\Services\Database\DatabaseExportRules;
use App\Services\Deployment\RuntimeLogPolicy;
use App\Services\Runtime\PilotRuntimeLimitService;
use App\Services\Schedule\SchedulePolicy;
use App\Services\Uptime\UptimePolicy;
use App\Services\Usage\UsagePolicy;
use App\Support\Domains\ProjectDomainGenerator;

$emailDeliveryOverride = env('SAKALA_EMAIL_DELIVERY_ENABLED');
$edgeStaleAfterSeconds = env('SAKALA_EDGE_STALE_AFTER_SECONDS');

return [
    'console_url' => env('SAKALA_CONSOLE_URL', 'http://localhost:5173'),

    // Opening the link of a verification or email change email leads to a Console
    // page with a button instead of applying it at once, so a link scanner cannot
    // verify an address. Turn on only with a Console that has /verify-email and
    // /confirm-email-change.
    'email_link_confirmation_enabled' => (bool) env('SAKALA_EMAIL_LINK_CONFIRMATION_ENABLED', false),

    // The public site that serves /privasi and /syarat, linked from every email footer.
    'landing_url' => env('SAKALA_LANDING_URL', 'https://sakala.dev'),

    // The logo in every email header: an absolute HTTPS URL to a 280 x 118 PNG,
    // shown at 140 x 59. sakala.dev serves it from a path that never changes.
    'mail_logo_url' => env('SAKALA_MAIL_LOGO_URL', 'https://sakala.dev/email/sakala-logo@2x.png'),

    // Whether email can really reach people. When the env is unset or empty it
    // follows mail.default (same env and default as config/mail.php): the log
    // and array mailers deliver nothing. Local development sets it to true on
    // purpose, because it reads the links from the log.
    'email_delivery_enabled' => $emailDeliveryOverride === null || $emailDeliveryOverride === ''
        ? ! in_array(env('MAIL_MAILER', 'log'), ['log', 'array'], true)
        : filter_var($emailDeliveryOverride, FILTER_VALIDATE_BOOLEAN),

    'rate_limits' => [
        'api' => (int) env('SAKALA_API_RATE_LIMIT', 240),
        'api_guest' => (int) env('SAKALA_API_GUEST_RATE_LIMIT', 60),
        'login' => (int) env('SAKALA_LOGIN_RATE_LIMIT', 5),
        'register' => (int) env('SAKALA_REGISTER_RATE_LIMIT', 5),
        'oauth' => (int) env('SAKALA_OAUTH_RATE_LIMIT', 10),
        'email_verification' => (int) env('SAKALA_EMAIL_VERIFICATION_RATE_LIMIT', 5),
        'feedback' => (int) env('SAKALA_FEEDBACK_RATE_LIMIT', 5),
        'password_reset' => (int) env('SAKALA_PASSWORD_RESET_RATE_LIMIT', 5),
        'account_security' => (int) env('SAKALA_ACCOUNT_SECURITY_RATE_LIMIT', 5),
        // Second factor at login: codes per minute per account, and per IP
        // across accounts. A class behind one campus NAT shares the latter.
        'two_factor_challenge' => (int) env('SAKALA_TWO_FACTOR_CHALLENGE_RATE_LIMIT', 5),
        'two_factor_challenge_ip' => (int) env('SAKALA_TWO_FACTOR_CHALLENGE_IP_RATE_LIMIT', 20),
        // Wrong codes per hour per account, at login and when confirming again.
        'two_factor_failures' => (int) env('SAKALA_TWO_FACTOR_FAILURE_LIMIT', 30),
        'two_factor_enrol' => (int) env('SAKALA_TWO_FACTOR_ENROL_RATE_LIMIT', 10),
        // Enrolling, renewing recovery codes, and turning it off, per minute per account.
        'two_factor_settings' => (int) env('SAKALA_TWO_FACTOR_SETTINGS_RATE_LIMIT', 10),
        'inspection' => (int) env('SAKALA_INSPECTION_RATE_LIMIT', 5),
        // Per hour, unlike the others: an export is the heaviest read a user can ask for.
        'account_export' => (int) env('SAKALA_ACCOUNT_EXPORT_RATE_LIMIT', 3),
        // Per hour per user: each invitation sends an email to an address the user chose.
        'workspace_invitations' => (int) env('SAKALA_WORKSPACE_INVITATION_RATE_LIMIT', 20),
        // Per minute per visitor IP and project slug: the sleeping page of a
        // project asks to wake it on every reload, every 3 seconds.
        'project_wake' => (int) env('SAKALA_PROJECT_WAKE_RATE_LIMIT', 6),
        // Per minute per Edge address: GET edge/v1/routes, polled every few
        // seconds by each Edge instance.
        'edge' => (int) env('SAKALA_EDGE_RATE_LIMIT', 120),
        // Per minute per IP: the button after a verification or email change link.
        'email_link' => (int) env('SAKALA_EMAIL_LINK_RATE_LIMIT', 60),
        // Per minute per IP: the signed one-click unsubscribe link in alert emails.
        'notification_unsubscribe' => (int) env('SAKALA_NOTIFICATION_UNSUBSCRIBE_RATE_LIMIT', 10),
        // Per hour per IP: the public abuse report form.
        'abuse_report' => (int) env('SAKALA_ABUSE_REPORT_RATE_LIMIT', AbuseReportRules::DEFAULT_REPORTS_PER_HOUR),
        // Per hour per user: appeals against a suspension.
        'suspension_appeal' => (int) env('SAKALA_SUSPENSION_APPEAL_RATE_LIMIT', AbuseReportRules::DEFAULT_APPEALS_PER_HOUR),
        // Per minute per custom domain and, separately, per user: "check now"
        // asks the domain's name servers several questions each time (ADR-024).
        'custom_domain_check' => (int) env('SAKALA_CUSTOM_DOMAIN_CHECK_RATE_LIMIT', 6),
        // Per minute per user: requesting, confirming, and releasing a campus
        // verification (ADR-025). Code emails have their own limits in
        // campus_verification.
        'campus_verification' => (int) env('SAKALA_CAMPUS_VERIFICATION_RATE_LIMIT', 10),
        // Per minute per user: joining a class through its link (ADR-026),
        // so a link cannot be guessed by trying tokens.
        'classroom_join' => (int) env('SAKALA_CLASSROOM_JOIN_RATE_LIMIT', 10),
        // Per minute per IP: reading a class link without a session (ADR-026).
        'classroom_invite' => (int) env('SAKALA_CLASSROOM_INVITE_RATE_LIMIT', 60),
        // Per minute per user: checking or importing a CSV roster and
        // resending an invitation (ADR-026).
        'classroom_roster' => (int) env('SAKALA_CLASSROOM_ROSTER_RATE_LIMIT', 10),
        // "Periksa ulang" on an assignment (ADR-026): checks of one project per
        // minute, and rounds over a whole class per 10 minutes. Each check is a
        // GET to a participant's application, so they stay rare.
        'assignment_recheck' => (int) env('SAKALA_ASSIGNMENT_RECHECK_RATE_LIMIT', 1),
        'assignment_recheck_round' => (int) env('SAKALA_ASSIGNMENT_RECHECK_ROUND_RATE_LIMIT', 1),
        // Per minute per user: searching a project's runtime logs. Each search
        // scans up to 7 days of one project's lines.
        'log_search' => (int) env('SAKALA_LOG_SEARCH_RATE_LIMIT', 30),
        // Per hour per user: creating and regenerating personal access tokens
        // (api #130). Each one is a new credential and a notification.
        'api_token_create' => env('SAKALA_API_TOKEN_CREATE_RATE_LIMIT', ApiTokenPolicy::DEFAULT_CREATE_PER_HOUR),
        // Per hour per user: asking for a database export, and download links
        // for one. Each is audited and tells every owner.
        'database_export' => env('SAKALA_DATABASE_EXPORT_RATE_LIMIT', DatabaseExportRules::DEFAULT_REQUESTS_PER_HOUR),
        'database_export_link' => env('SAKALA_DATABASE_EXPORT_LINK_RATE_LIMIT', DatabaseExportRules::DEFAULT_LINKS_PER_HOUR),
        // Per minute per personal access token: every request to /api/token/v1.
        'token_api' => env('SAKALA_TOKEN_API_RATE_LIMIT', ApiTokenPolicy::DEFAULT_REQUESTS_PER_MINUTE),
        // Per minute per personal access token, on top of token_api: deploy,
        // rollback, cancel, and variable changes through /api/token/v1.
        'token_api_write' => env('SAKALA_TOKEN_API_WRITE_RATE_LIMIT', ApiTokenPolicy::DEFAULT_WRITES_PER_MINUTE),
    ],

    // Current versions of the published documents, stored per user on acceptance.
    // A new terms or acceptable use version asks every user to accept again; a new
    // privacy notice does not, because it is a notice and not what processing rests on.
    // A version can be published before it takes effect, as the privacy notice
    // promises for meaningful changes: until `effective_at`, the document's entry
    // in `previous_versions` stays the current one, so what the API records and
    // reports is the version in force. An empty `effective_at` means at once.
    'legal' => [
        'versions' => [
            'terms' => env('SAKALA_LEGAL_TERMS_VERSION', 'syarat-v1'),
            'acceptable_use' => env('SAKALA_LEGAL_ACCEPTABLE_USE_VERSION', 'penggunaan-wajar-v1'),
            'privacy_notice' => env('SAKALA_LEGAL_PRIVACY_NOTICE_VERSION', 'privasi-v6'),
        ],
        'effective_at' => [
            // privasi-v6 is announced on 29 December 2026 and in force from
            // 5 January 2027 00:00 WIB; privasi-v5 applies until then.
            'privacy_notice' => env('SAKALA_LEGAL_PRIVACY_NOTICE_EFFECTIVE_AT', '2027-01-05T00:00:00+07:00'),
        ],
        'previous_versions' => [
            'privacy_notice' => env('SAKALA_LEGAL_PRIVACY_NOTICE_PREVIOUS_VERSION', 'privasi-v5'),
        ],
    ],

    'contact' => [
        'abuse_email' => env('SAKALA_ABUSE_EMAIL', 'abuse@sakala.dev'),
        'privacy_email' => env('SAKALA_PRIVACY_EMAIL', 'privacy@sakala.dev'),
        // Everything else, such as questions about the terms.
        'general_email' => env('SAKALA_CONTACT_EMAIL', 'info@sakala.dev'),
    ],

    'account' => [
        // Most items per collection in one data export.
        'export_max_items' => (int) env('SAKALA_ACCOUNT_EXPORT_MAX_ITEMS', 1000),
        // How long after a provider login an account without a password may do
        // something that asks for re-authentication.
        'oauth_reauthentication_minutes' => (int) env('SAKALA_OAUTH_REAUTHENTICATION_MINUTES', 15),
        // How long a login, or a confirmation on `auth/confirm`, lets a session
        // change its two-factor settings.
        'reauthentication_minutes' => (int) env('SAKALA_REAUTHENTICATION_MINUTES', 15),
    ],

    'notifications' => [
        'retention_days' => (int) env('SAKALA_NOTIFICATION_RETENTION_DAYS', 90),
        // At most one email per user, project, and kind of alert in this many
        // minutes; the next one says how many were held back. 0 sends every one.
        'email_coalesce_minutes' => (int) env('SAKALA_NOTIFICATION_EMAIL_COALESCE_MINUTES', 30),
    ],

    'project' => [
        'default_domain' => env('SAKALA_PROJECT_DEFAULT_DOMAIN', ProjectDomainGenerator::DEFAULT_BASE_DOMAIN),
        'url_scheme' => env('SAKALA_PROJECT_URL_SCHEME', 'https'),
        'url_port' => env('SAKALA_PROJECT_URL_PORT'),
        // A deleted project is kept this long, then projects:purge-deleted
        // removes it for good. GET app/pilot-limits gives the console this number.
        'deleted_retention_days' => (int) env('SAKALA_DELETED_PROJECT_RETENTION_DAYS', 30),
        // A running project without a request for this many minutes is put to
        // sleep by projects:sleep-idle, on nodes that advertise `idle-sleep`.
        // 0 turns idle sleep off. GET app/pilot-limits gives the console this number.
        'idle_sleep_minutes' => max(0, (int) env('SAKALA_PROJECT_IDLE_SLEEP_MINUTES', 0)),
        // Deployments a workspace may create per rolling hour; every deployment
        // builds an image. Applies to workspaces without a limit profile and to
        // profiles without their own value. Empty means the default, 0 turns
        // the limit off (PilotRuntimeLimitService::maxBuildsPerHourFor()).
        'max_builds_per_hour' => env('SAKALA_PROJECT_MAX_BUILDS_PER_HOUR', PilotRuntimeLimitService::DEFAULT_MAX_BUILDS_PER_HOUR),
        'reserved_slugs' => [
            'api', 'app', 'console', 'agent', 'admin', 'www', 'sakala', 'webhook', 'docs',
            'support', 'help', 'status', 'mail', 'test', 'run',
            // Hosted staging serves its projects under staging.<default_domain>.
            'staging',
            // Managed object storage serves S3 at s3.<default_domain> (ADR-021);
            // that host-level site wins over the project wildcard.
            's3',
            // Custom domains point a CNAME at edge.<default_domain> (ADR-024);
            // that explicit record wins over the project wildcard.
            'edge',
        ],
    ],

    'agent' => [
        'command_batch_size' => (int) env('SAKALA_AGENT_COMMAND_BATCH_SIZE', 10),
        // Protocol revisions this control plane can schedule workload for.
        // Nodes reporting another revision may heartbeat but receive no commands.
        'supported_protocol_versions' => array_values(array_filter(array_map(
            static fn (string $value): int => (int) trim($value),
            explode(',', (string) env('SAKALA_AGENT_SUPPORTED_PROTOCOL_VERSIONS', '4')),
        ))),
        // A node whose last heartbeat is older than this is not scheduled work.
        'offline_after_seconds' => (int) env('SAKALA_AGENT_OFFLINE_AFTER_SECONDS', 60),
        // Added to a command's execution timeout to form its lease after
        // claim; covers the agent's post-commit finalization grace and HTTP
        // round trips before the control plane treats the command as abandoned.
        'lease_grace_seconds' => (int) env('SAKALA_AGENT_LEASE_GRACE_SECONDS', 60),
    ],

    'edge' => [
        // How long GET edge/v1/routes reuses a built route table. Bounds how
        // stale a route can be; 0 builds it on every request. See
        // docs/EDGE_API.md.
        'routes_cache_seconds' => max(0, (int) env('SAKALA_EDGE_ROUTES_CACHE_SECONDS', 5)),

        // How long an Edge may stay stale, report a failing status, or serve
        // an older revision before edge:check-health alerts the admins. Unset
        // or empty uses the default. See docs/EDGE_API.md#pemantauan.
        'stale_after_seconds' => $edgeStaleAfterSeconds === null || $edgeStaleAfterSeconds === ''
            ? EvaluateEdgeHealthAction::DEFAULT_STALE_AFTER_SECONDS
            : max(1, (int) $edgeStaleAfterSeconds),
    ],

    'deployments' => [
        // Walk deployments through a fake lifecycle without a runtime node.
        // Only for local development of the console; never enable where a
        // real agent is connected, because both would drive the same record.
        'simulate' => (bool) env('SAKALA_SIMULATE_DEPLOYMENTS', false),
        // How long a deployment created while the project's inspection is
        // still running waits for it before failing with inspection_timeout.
        // Inspection usually takes under a minute, but it queues behind
        // builds on a busy node. At least a minute: the sweep runs each minute.
        'inspection_wait_seconds' => max(60, (int) env('SAKALA_DEPLOYMENT_INSPECTION_WAIT_SECONDS', 900)),
    ],

    'usage_signals' => [
        'retention_days' => (int) env('SAKALA_USAGE_SIGNALS_RETENTION_DAYS', 30),
        'repeat_failure_threshold' => (int) env('SAKALA_USAGE_SIGNALS_REPEAT_FAILURE_THRESHOLD', 3),
    ],

    'metrics' => [
        // Per-project CPU, memory, and restart metrics from heartbeats (#128).
        // Minute rows serve the 1h, 6h, and 24h ranges, so keeping them less
        // than 24 hours leaves the start of the 24h range empty. The roll-up
        // needs the previous hour of minute rows, hence the floor of 2.
        'minute_retention_hours' => max(2, (int) env('SAKALA_METRICS_MINUTE_RETENTION_HOURS', 24)),
        // Hourly rows serve the 7d and 30d ranges.
        'hourly_retention_days' => max(1, (int) env('SAKALA_METRICS_HOURLY_RETENTION_DAYS', 30)),
    ],

    // Usage metering (docs/USAGE_METERING.md): what each project and workspace
    // used per WIB day. Off by default, so an installation collects nothing
    // new until an operator turns it on. Production stays off until the
    // privacy notice that covers it (privasi-v6) is in force.
    'usage_metering' => [
        'enabled' => (bool) env('SAKALA_USAGE_METERING_ENABLED', false),
        // Months the daily usage and the samples behind it are kept
        // (usage:prune, which runs whether or not metering is on).
        'retention_months' => env('SAKALA_USAGE_RETENTION_MONTHS', UsagePolicy::DEFAULT_RETENTION_MONTHS),
    ],

    'quota_notices' => [
        // Tells people when a quota of their workspace is nearly or fully used
        // (quotas:check). Turning it on starts silently.
        'enabled' => (bool) env('SAKALA_QUOTA_NOTICES_ENABLED', false),
    ],

    // Abuse reports (docs/ABUSE.md): the public form, the admin queue, and
    // appeals against a suspension. The
    // form also needs services.turnstile.secret. Production stays off until the
    // privacy notice and acceptable use policy that cover it (privasi-v7,
    // penggunaan-wajar-v2) are in force.
    'abuse_reports' => [
        'enabled' => (bool) env('SAKALA_ABUSE_REPORTS_ENABLED', false),
    ],

    // Abuse detectors (docs/ABUSE.md), each off by default and only with
    // abuse_reports on. An empty or invalid threshold means the default.
    'abuse_detectors' => [
        // New outbound connections from nodes with the `egress-watch`
        // capability, kept 14 days. Off, the counts are thrown away.
        'egress' => [
            'enabled' => (bool) env('SAKALA_ABUSE_EGRESS_DETECTION_ENABLED', false),
            // Suspends a project that keeps scanning, without an admin.
            'auto_suspend' => (bool) env('SAKALA_ABUSE_AUTO_SUSPEND_EGRESS', false),
            // All per project and minute.
            'suspect_pairs' => env('SAKALA_ABUSE_EGRESS_SUSPECT_PAIRS', DetectorRules::DEFAULT_SUSPECT_PAIRS),
            'suspect_ips' => env('SAKALA_ABUSE_EGRESS_SUSPECT_IPS', DetectorRules::DEFAULT_SUSPECT_IPS),
            // Must stay below what the node's rate limit lets through (600 a
            // minute per container by default), or it is never reached.
            'severe_off_web_pairs' => env('SAKALA_ABUSE_EGRESS_SEVERE_PAIRS', DetectorRules::DEFAULT_SEVERE_OFF_WEB_PAIRS),
            'fanout_ips' => env('SAKALA_ABUSE_EGRESS_FANOUT_IPS', DetectorRules::DEFAULT_FANOUT_IPS),
        ],
        // Containers at their CPU limit for an hour (abuse:detect-cpu).
        'cpu' => [
            'enabled' => (bool) env('SAKALA_ABUSE_CPU_DETECTION_ENABLED', false),
            'percent' => env('SAKALA_ABUSE_CPU_PERCENT', DetectorRules::DEFAULT_CPU_PERCENT),
            'minutes' => env('SAKALA_ABUSE_CPU_MINUTES', DetectorRules::DEFAULT_CPU_MINUTES),
        ],
    ],

    'databases' => [
        // Managed PostgreSQL databases (ADR-020). Defaults for a workspace whose
        // limit profile leaves the field empty, and for a workspace without a
        // profile, personal or team. 0 allows none: no database can be created,
        // and with no storage every database of the workspace is locked. Empty
        // values fall back to the defaults below.
        'default_max_count' => env('SAKALA_DATABASE_DEFAULT_MAX_COUNT', PilotRuntimeLimitService::DEFAULT_MAX_DATABASES),
        'default_max_storage_mb' => env('SAKALA_DATABASE_DEFAULT_MAX_STORAGE_MB', PilotRuntimeLimitService::DEFAULT_MAX_DATABASE_STORAGE_MB),
    ],

    // "Unduh isi database" (docs/DATABASE.md, "Ekspor isi database"): an owner
    // asks for a pg_dump file and downloads it through a link. Off by default:
    // the endpoints answer 404 and nothing is sent to a node. Also needs
    // SAKALA_TWO_FACTOR_ENABLED, because confirming one's identity answers 404
    // without it, and the endpoint and key of the export bucket below
    // (config/filesystems.php). Turned off again, new exports and links are
    // refused while deleting files keeps running.
    'database_exports' => [
        'enabled' => (bool) env('SAKALA_DATABASE_EXPORTS_ENABLED', false),
        // Workspaces that see the feature, comma separated; empty means all.
        'workspace_ids' => env('SAKALA_DATABASE_EXPORTS_WORKSPACE_IDS', ''),
        // How long a file is kept, from the moment the export is asked for.
        'lifetime_hours' => env('SAKALA_DATABASE_EXPORT_LIFETIME_HOURS', DatabaseExportRules::DEFAULT_LIFETIME_HOURS),
        // Largest database and largest file, in MB.
        'max_database_mb' => env('SAKALA_DATABASE_EXPORT_MAX_DATABASE_MB', DatabaseExportRules::DEFAULT_MAX_DATABASE_MB),
        'max_file_mb' => env('SAKALA_DATABASE_EXPORT_MAX_FILE_MB', DatabaseExportRules::DEFAULT_MAX_FILE_MB),
        // Exports per 24 hours whose dump ran, also the ones that failed.
        'max_per_database' => env('SAKALA_DATABASE_EXPORT_MAX_PER_DATABASE', DatabaseExportRules::DEFAULT_MAX_PER_DATABASE),
        'max_per_workspace' => env('SAKALA_DATABASE_EXPORT_MAX_PER_WORKSPACE', DatabaseExportRules::DEFAULT_MAX_PER_WORKSPACE),
        // Quota of the export bucket in MB, as the operator set it on RustFS.
        'bucket_quota_mb' => env('SAKALA_DATABASE_EXPORT_BUCKET_QUOTA_MB', DatabaseExportRules::DEFAULT_BUCKET_QUOTA_MB),
    ],

    'buckets' => [
        // Managed S3 buckets (ADR-021). Defaults for a workspace whose limit
        // profile leaves the field empty, and for a workspace without a
        // profile, personal or team. Both are 0 because a bucket quota commits
        // real disk: workspaces are opened one by one through limit profiles.
        // 0 storage refuses new buckets and quota increases; existing buckets
        // keep their quotas. Empty values fall back to the defaults below.
        'default_max_count' => env('SAKALA_BUCKET_DEFAULT_MAX_COUNT', PilotRuntimeLimitService::DEFAULT_MAX_BUCKETS),
        'default_max_storage_mb' => env('SAKALA_BUCKET_DEFAULT_MAX_STORAGE_MB', PilotRuntimeLimitService::DEFAULT_MAX_BUCKET_STORAGE_MB),
        // Quota of a new bucket created without `quota_mb`, in MB, capped at
        // what the workspace has left.
        'default_quota_mb' => env('SAKALA_BUCKET_DEFAULT_QUOTA_MB', BucketQuotaPolicy::DEFAULT_QUOTA_MB),
    ],

    // Worker processes (ADR-022): containers of a deployment's image that run
    // another command next to `web`, such as a queue worker. Off by default,
    // so an installation changes nothing until an operator turns it on: the
    // endpoints answer 404, DeployProject never carries `processes`, and no
    // worker container is counted.
    'workers' => [
        'enabled' => (bool) env('SAKALA_WORKERS_ENABLED', false),
        // Worker containers a workspace may run at once, for a workspace whose
        // limit profile leaves the field empty and one without a profile. They
        // also count against max_active_containers. Empty means the default;
        // 0 allows none.
        'default_max_containers' => env('SAKALA_WORKER_DEFAULT_MAX_CONTAINERS', PilotRuntimeLimitService::DEFAULT_MAX_WORKER_CONTAINERS),
    ],

    // Scheduled jobs (ADR-022): the API records each due slot and runs it as a
    // RunJob container from the live image. Off by default for the same
    // reason as workers: schedules:dispatch does nothing and the endpoints
    // answer 404.
    'schedules' => [
        'enabled' => (bool) env('SAKALA_SCHEDULES_ENABLED', false),
        // Defaults for a workspace whose limit profile leaves the field empty
        // and one without a profile. Empty values fall back to the defaults.
        'default_max_count' => env('SAKALA_SCHEDULE_DEFAULT_MAX_COUNT', PilotRuntimeLimitService::DEFAULT_MAX_SCHEDULES),
        'default_min_interval_minutes' => env('SAKALA_SCHEDULE_DEFAULT_MIN_INTERVAL_MINUTES', PilotRuntimeLimitService::DEFAULT_MIN_SCHEDULE_INTERVAL_MINUTES),
        'default_max_concurrent_runs' => env('SAKALA_SCHEDULE_DEFAULT_MAX_CONCURRENT_RUNS', PilotRuntimeLimitService::DEFAULT_MAX_CONCURRENT_JOB_RUNS),
        // A slot that has not started this many minutes after its time (or
        // within its interval, if shorter) is recorded as missed.
        'start_deadline_minutes' => max(1, (int) env('SAKALA_SCHEDULE_START_DEADLINE_MINUTES', SchedulePolicy::DEFAULT_START_DEADLINE_MINUTES)),
        // Finished runs kept per schedule; older ones are deleted.
        'runs_kept' => max(1, (int) env('SAKALA_SCHEDULE_RUNS_KEPT', SchedulePolicy::DEFAULT_RUNS_KEPT)),
        // Failed, timed out, or lost runs in a row before a schedule is paused.
        'pause_after_failures' => max(1, (int) env('SAKALA_SCHEDULE_PAUSE_AFTER_FAILURES', SchedulePolicy::DEFAULT_PAUSE_AFTER_FAILURES)),
    ],

    // Managed Valkey stores (ADR-023). Off by default, so an installation
    // changes nothing until an operator turns it on: the endpoints answer
    // 404, DeployProject and RunJob never carry `valkey`, and no REDIS_*
    // variable is injected. Production stays off until the privacy notice
    // that covers Valkey is in force.
    'valkey' => [
        'enabled' => (bool) env('SAKALA_VALKEY_ENABLED', false),
        // Stores a workspace may hold, and the `maxmemory` they may reserve
        // together in MB, for a workspace whose limit profile leaves the field
        // empty and one without a profile. Both 0: a store is permanent memory
        // on the node, so workspaces are opened one by one through limit
        // profiles. Empty values fall back to the defaults.
        'default_max_count' => env('SAKALA_VALKEY_DEFAULT_MAX_COUNT', PilotRuntimeLimitService::DEFAULT_MAX_VALKEYS),
        'default_max_memory_mb' => env('SAKALA_VALKEY_DEFAULT_MAX_MEMORY_MB', PilotRuntimeLimitService::DEFAULT_MAX_VALKEY_MEMORY_MB),
    ],

    // Custom domains for projects (ADR-024). Off by default, so an
    // installation changes nothing until an operator turns it on: the
    // endpoints answer 404, no command carries `custom_domains`, the Edge
    // route table has no custom part, and custom-domains:check does nothing.
    // Production stays off until the privacy notice that names Let's Encrypt
    // is in force.
    'custom_domains' => [
        'enabled' => (bool) env('SAKALA_CUSTOM_DOMAINS_ENABLED', false),
        // The stable name users point a CNAME at; empty means
        // edge.<SAKALA_PROJECT_DEFAULT_DOMAIN>. It must resolve to the Edge
        // addresses: an apex domain passes when its addresses equal these.
        'target' => env('SAKALA_CUSTOM_DOMAIN_TARGET'),
        // Custom domains a workspace may hold, for a workspace whose limit
        // profile leaves the field empty and one without a profile. Empty
        // means the default; 0 allows none.
        'default_max_count' => env('SAKALA_CUSTOM_DOMAIN_DEFAULT_MAX_COUNT', PilotRuntimeLimitService::DEFAULT_MAX_CUSTOM_DOMAINS),
        // Zones that are never a custom domain, comma separated; names under
        // them are refused too. The project domain is always refused. Keep it
        // equal to SAKALA_CUSTOM_DOMAIN_FORBIDDEN_ZONES on the agents and
        // SAKALA_EDGE_CUSTOM_DOMAIN_FORBIDDEN_ZONES on the Edge.
        'forbidden_zones' => env('SAKALA_CUSTOM_DOMAIN_FORBIDDEN_ZONES', CustomDomainPolicy::DEFAULT_FORBIDDEN_ZONES),
        // Recursive resolvers (IP addresses, comma separated) used to find a
        // domain's name servers and to resolve the target; empty uses
        // /etc/resolv.conf. Records of the domain itself are asked from its
        // authoritative name servers.
        'resolvers' => env('SAKALA_CUSTOM_DOMAIN_RESOLVERS', ''),
        'dns_timeout_seconds' => env('SAKALA_CUSTOM_DOMAIN_DNS_TIMEOUT_SECONDS', CustomDomainPolicy::DEFAULT_DNS_TIMEOUT_SECONDS),
        // The Public Suffix List file; empty uses the copy shipped in
        // resources/data (docs/CUSTOM_DOMAINS.md says how to refresh it).
        'public_suffix_list_path' => env('SAKALA_PUBLIC_SUFFIX_LIST_PATH'),
        // Timing of the checks, in minutes, so staging can shorten them. Empty
        // values fall back to the defaults in CustomDomainPolicy: a pending
        // claim every minute for 30 minutes, then every 15 minutes, and
        // failed after 72 hours; an active domain every 6 hours, an email
        // after 24 hours of failing checks, disabled after 72; a disabled
        // domain daily for 30 days.
        'pending_fast_window_minutes' => env('SAKALA_CUSTOM_DOMAIN_PENDING_FAST_WINDOW_MINUTES'),
        'pending_interval_minutes' => env('SAKALA_CUSTOM_DOMAIN_PENDING_INTERVAL_MINUTES'),
        'pending_expire_minutes' => env('SAKALA_CUSTOM_DOMAIN_PENDING_EXPIRE_MINUTES'),
        'recheck_minutes' => env('SAKALA_CUSTOM_DOMAIN_RECHECK_MINUTES'),
        'warn_after_minutes' => env('SAKALA_CUSTOM_DOMAIN_WARN_AFTER_MINUTES'),
        'disable_after_minutes' => env('SAKALA_CUSTOM_DOMAIN_DISABLE_AFTER_MINUTES'),
        'disabled_recheck_minutes' => env('SAKALA_CUSTOM_DOMAIN_DISABLED_RECHECK_MINUTES'),
        'reactivation_window_minutes' => env('SAKALA_CUSTOM_DOMAIN_REACTIVATION_WINDOW_MINUTES'),
    ],

    // Campus email verification (ADR-025): an account that proves it holds an
    // address under an allowed suffix gets the "Kampus terverifikasi" limit
    // profile on its personal workspace. Off by default; while off the
    // endpoints answer 404 and the sweep does nothing.
    'campus_verification' => [
        'enabled' => (bool) env('SAKALA_CAMPUS_VERIFICATION_ENABLED', false),
        // An account that registers with email and password under a campus
        // address is verified by the button that verifies its email, without a
        // code. Needs `email_link_confirmation_enabled`. On sakala.app it stays
        // off until the privacy notice that describes it (privasi-v7) is in force.
        'signup_enabled' => (bool) env('SAKALA_CAMPUS_SIGNUP_VERIFICATION_ENABLED', false),
        // Verified and grace claims allowed at once across the installation.
        // Empty means CampusVerificationPolicy::DEFAULT_MAX_ACTIVE; 0 allows none.
        'max_active' => env('SAKALA_CAMPUS_VERIFICATION_MAX_ACTIVE'),
        // Public suffixes (`ac.id`) or registrable domains (`kampus.ac.id`),
        // comma separated. Empty allows no address. Matched with the ICANN
        // section of the Public Suffix List.
        'email_suffixes' => env('SAKALA_CAMPUS_EMAIL_SUFFIXES', ''),
        // Host suffixes refused besides the admin's blocks in
        // institution_domains, comma separated: `alumni.kampus.ac.id`.
        'blocked_domains' => env('SAKALA_CAMPUS_EMAIL_BLOCKED_DOMAINS', ''),
        // Code emails, so the feature cannot flood campus inboxes or use up
        // the email quota shared with password resets. Empty means the
        // defaults in CampusVerificationPolicy: 3 per account per hour, 3 per
        // account and address per day, 10 per address per day from every
        // account together (past it nothing is sent, the answer stays the
        // same), 30 per institution per hour, 200 per day in total.
        'codes_per_user_per_hour' => env('SAKALA_CAMPUS_CODES_PER_USER_PER_HOUR'),
        'codes_per_user_address_per_day' => env('SAKALA_CAMPUS_CODES_PER_USER_ADDRESS_PER_DAY'),
        'codes_per_address_per_day' => env('SAKALA_CAMPUS_CODES_PER_ADDRESS_PER_DAY'),
        'codes_per_institution_per_hour' => env('SAKALA_CAMPUS_CODES_PER_INSTITUTION_PER_HOUR'),
        'codes_per_day' => env('SAKALA_CAMPUS_CODES_PER_DAY'),
    ],

    // Sakala Learn (ADR-026): classes on a team workspace whose limit profile
    // allows them, and one class seat workspace per participant. Off by
    // default; while off the endpoints answer 404.
    'learn' => [
        'enabled' => (bool) env('SAKALA_LEARN_ENABLED', false),
        // Classes a team may hold when its profile leaves `max_classrooms`
        // null. Empty means ClassroomRules::DEFAULT_MAX_CLASSROOMS (0): hosts
        // are opened one by one through limit profiles.
        'default_max_classrooms' => env('SAKALA_CLASSROOM_DEFAULT_MAX_COUNT'),
        // Participants per class when the host profile leaves
        // `max_classroom_participants` null. Empty means
        // ClassroomRules::DEFAULT_MAX_PARTICIPANTS.
        'default_max_participants' => env('SAKALA_CLASSROOM_DEFAULT_MAX_PARTICIPANTS'),
        // Running containers of all seats of one class together, and their
        // builds per rolling hour, when the host profile leaves
        // `max_classroom_active_containers` or `max_classroom_builds_per_hour`
        // null. Empty means ClassroomRules::DEFAULT_MAX_ACTIVE_CONTAINERS (3)
        // and DEFAULT_MAX_BUILDS_PER_HOUR (20). 0 lets no seat container run,
        // and turns the class build limit off.
        'default_max_active_containers' => env('SAKALA_CLASSROOM_DEFAULT_MAX_ACTIVE_CONTAINERS'),
        'default_max_builds_per_hour' => env('SAKALA_CLASSROOM_DEFAULT_MAX_BUILDS_PER_HOUR'),
        // Daily limits on class invitation emails (ClassroomInviteThrottle),
        // apart from the quota password resets share. Empty means the
        // ClassroomRules::DEFAULT_INVITATION_EMAILS_* values (300, 200, 3).
        'invitation_emails_per_day' => env('SAKALA_CLASSROOM_INVITE_EMAILS_PER_DAY'),
        'invitation_emails_per_class_per_day' => env('SAKALA_CLASSROOM_INVITE_EMAILS_PER_CLASS_PER_DAY'),
        'invitation_emails_per_address_per_day' => env('SAKALA_CLASSROOM_INVITE_EMAILS_PER_ADDRESS_PER_DAY'),
        // The queue assignment checks (RunAssignmentCheckJob) go to. Each check
        // may hold a worker for up to 10 seconds. `default` keeps a self-hosted
        // install unchanged; hosted uses `learn-checks` with a worker on
        // `--queue=default,learn-checks`, so email always goes first.
        'check_queue' => env('SAKALA_LEARN_CHECK_QUEUE', 'default'),
        // Emergency switch: classrooms:sweep skips deleting seats (the class
        // purge and seats of removed participants) and logs a warning each
        // run. Reminders and the archive still run. Data then outlives the
        // retention participants were told, so turn it back off soon.
        'purge_paused' => (bool) env('SAKALA_CLASSROOM_PURGE_PAUSED', false),
    ],

    // Runtime log search: what a project's running containers printed in the
    // last days, searchable per project. Off by default, so an installation
    // changes nothing until an operator turns it on: the endpoint answers 404,
    // retention and log budgets stay as before, and DeployProject carries no
    // `log_bounds.runtime_max_bytes_per_day`. Production stays off until the
    // privacy notice that covers it is in force.
    'runtime_log_search' => [
        'enabled' => (bool) env('SAKALA_RUNTIME_LOG_SEARCH_ENABLED', false),
        // Runtime bytes one project may store per UTC day. Lines over it are
        // acknowledged and dropped; build logs keep their own budget.
        'daily_bytes' => env('SAKALA_RUNTIME_LOG_DAILY_BYTES', RuntimeLogPolicy::DEFAULT_DAILY_BYTES),
        // How long one search may run before it answers LOG_SEARCH_TOO_BROAD.
        'timeout_ms' => env('SAKALA_LOG_SEARCH_TIMEOUT_MS', RuntimeLogPolicy::DEFAULT_SEARCH_TIMEOUT_MS),
    ],

    // Uptime alerts: the agent probes each running app (GET / through the
    // router container, the readiness rule) and reports the results in its
    // heartbeat; the API tells owners when an app stops answering and when
    // it answers again. Off by default, so an installation changes nothing
    // until an operator turns it on: probes in the heartbeat are validated
    // and ignored, and the uptime endpoint answers 404. Production stays off
    // until the privacy notice that covers it is in force.
    'uptime' => [
        'enabled' => (bool) env('SAKALA_UPTIME_ALERTS_ENABLED', false),
        // Failed checks in a row before an app counts as down, and answered
        // checks in a row before it counts as up again. Empty means the default.
        'failures_before_alert' => env('SAKALA_UPTIME_FAILURES_BEFORE_ALERT', UptimePolicy::DEFAULT_FAILURES_BEFORE_ALERT),
        'successes_before_recovery' => env('SAKALA_UPTIME_SUCCESSES_BEFORE_RECOVERY', UptimePolicy::DEFAULT_SUCCESSES_BEFORE_RECOVERY),
        // Ended incidents are kept this many days (uptime:prune).
        'incident_retention_days' => env('SAKALA_UPTIME_INCIDENT_RETENTION_DAYS', UptimePolicy::DEFAULT_INCIDENT_RETENTION_DAYS),
        // A project without a check for this long is no longer monitored
        // (uptime:sweep), and its open incident ends without an email. Keep
        // it at least 2.5 times the agents' probe interval; values below
        // UptimePolicy::MIN_STALE_AFTER_SECONDS (300, 2.5 x the agent's
        // 120-second maximum) are raised to it.
        'stale_after_seconds' => env('SAKALA_UPTIME_STALE_AFTER_SECONDS', UptimePolicy::DEFAULT_STALE_AFTER_SECONDS),
    ],

    // Static sites without a container (design audit/DESIGN_SEO_SLEEP_2026-12-11.md,
    // part a). Off by default, so an installation changes nothing until an
    // operator turns it on: DeployProject never carries `static_files`, and
    // every deployment stays `serving_mode: container`. On, a node with the
    // `static-files` capability gets `static_files: true` and may serve a
    // Railpack static site from its router; such a project never sleeps and
    // holds no container slot. Before downgrading an agent, turn this off and
    // redeploy every project served as files (docs/CONFIGURATION.md).
    'static_files' => [
        'enabled' => (bool) env('SAKALA_STATIC_FILES_ENABLED', false),
    ],

    // Personal access tokens for the CLI, CI, and AI agents (api #130, design
    // audit/DESIGN_API_TOKENS_CLI_2026-12-12.md). Off by default, so an
    // installation changes nothing until an operator turns it on: the token
    // management endpoints answer 404 and every bearer token is refused, even
    // one issued while it was on. Production stays off until the privacy
    // notice that covers it is in force.
    'api_tokens' => [
        'enabled' => (bool) env('SAKALA_API_TOKENS_ENABLED', false),
        // Unexpired tokens one user may hold, across workspaces.
        'max_per_user' => env('SAKALA_API_TOKENS_MAX_PER_USER', ApiTokenPolicy::DEFAULT_MAX_PER_USER),
        // The longest lifetime a token may get; the options are 7, 30, and 90
        // days. Values below 7 are raised to 7.
        'max_days' => env('SAKALA_API_TOKEN_MAX_DAYS', ApiTokenPolicy::DEFAULT_MAX_DAYS),
    ],

    // Two-factor authentication (docs/AUTHENTICATION.md#verifikasi-dua-langkah).
    // Off, nobody can enrol; an account that already did keeps its challenge
    // at login and can still turn it off itself.
    'two_factor' => [
        'enabled' => (bool) env('SAKALA_TWO_FACTOR_ENABLED', false),
    ],

    'workspaces' => [
        // Teams one user may own; users.max_owned_teams overrides it per user.
        'max_owned_teams_per_user' => (int) env('SAKALA_MAX_OWNED_TEAMS_PER_USER', 2),
        'invitation_ttl_hours' => (int) env('SAKALA_WORKSPACE_INVITATION_TTL_HOURS', 168),
        // How long an invitation is kept after its expiry, whether it was
        // answered, revoked, or left alone, so its link can still say why it
        // stopped working. workspaces:prune-invitations deletes it afterwards.
        'invitation_retention_hours' => (int) env('SAKALA_WORKSPACE_INVITATION_RETENTION_HOURS', 168),
        // Limits of a team without a limit profile: deliberately small, so
        // creating teams does not multiply quota. A team that needs more gets a
        // limit profile from an admin. Empty values fall back to these defaults;
        // memory and CPU fall back to the personal caps.
        'team_limits' => [
            'max_projects' => env('SAKALA_TEAM_MAX_PROJECTS', 2),
            'max_active_containers' => env('SAKALA_TEAM_MAX_ACTIVE_CONTAINERS', 2),
            'max_active_deployments' => env('SAKALA_TEAM_MAX_ACTIVE_DEPLOYMENTS', 1),
            'max_memory_mb' => env('SAKALA_TEAM_MAX_CONTAINER_MEMORY_MB'),
            'max_cpu_millis' => env('SAKALA_TEAM_MAX_CONTAINER_CPU_MILLIS'),
        ],
    ],

    // Limits of a personal workspace without a limit profile; the per_user names
    // predate workspaces and now mean "per workspace".
    'pilot_limits' => [
        'max_projects_per_user' => (int) env('SAKALA_MAX_PROJECTS_PER_USER', 3),
        'max_active_deployments_per_user' => (int) env('SAKALA_MAX_ACTIVE_DEPLOYMENTS_PER_USER', 2),
        'max_active_deployments_per_project' => (int) env('SAKALA_MAX_ACTIVE_DEPLOYMENTS_PER_PROJECT', 1),
        // Projects serving or being deployed at once. Null follows max_projects_per_user,
        // which can never bind, so the default changes nothing.
        'max_active_containers_per_workspace' => env('SAKALA_MAX_ACTIVE_CONTAINERS_PER_WORKSPACE'),
        'resources' => [
            'default_memory_mb' => (int) env('SAKALA_DEFAULT_CONTAINER_MEMORY_MB', 256),
            'max_memory_mb' => (int) env('SAKALA_MAX_CONTAINER_MEMORY_MB', 512),
            'default_cpu_millis' => (int) env('SAKALA_DEFAULT_CONTAINER_CPU_MILLIS', 500),
            'max_cpu_millis' => (int) env('SAKALA_MAX_CONTAINER_CPU_MILLIS', 1000),
            'default_pids_limit' => (int) env('SAKALA_DEFAULT_CONTAINER_PIDS_LIMIT', 128),
            'max_pids_limit' => (int) env('SAKALA_MAX_CONTAINER_PIDS_LIMIT', 256),
        ],
        'timeouts' => [
            'build_timeout_seconds' => (int) env('SAKALA_BUILD_TIMEOUT_SECONDS', 600),
            'start_timeout_seconds' => (int) env('SAKALA_START_TIMEOUT_SECONDS', 120),
            'command_timeout_seconds' => (int) env('SAKALA_COMMAND_TIMEOUT_SECONDS', 900),
        ],
        'log_retention_days' => (int) env('SAKALA_LOG_RETENTION_DAYS', 7),
        'log_bounds' => [
            'max_line_length' => (int) env('SAKALA_LOG_MAX_LINE_LENGTH', 4096),
            'max_batch_lines' => (int) env('SAKALA_LOG_MAX_BATCH_LINES', 500),
            'max_total_bytes' => (int) env('SAKALA_LOG_MAX_TOTAL_BYTES', 10 * 1024 * 1024),
            'max_request_bytes' => (int) env('SAKALA_LOG_MAX_REQUEST_BYTES', 1024 * 1024),
        ],
    ],
];
