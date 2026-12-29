<?php

declare(strict_types=1);

namespace App\Actions\System;

use App\Actions\Edge\EvaluateEdgeHealthAction;
use App\Actions\Edge\GetEdgeRouteTableAction;
use App\Data\Edge\EdgeCustomRouteData;
use App\Data\System\PlatformCheckData;
use App\Data\System\PlatformHealthData;
use App\Enums\AgentAuthStatus;
use App\Enums\EdgeHealthReason;
use App\Enums\PlatformCheckStatus;
use App\Models\AbuseReport;
use App\Models\AgentNode;
use App\Models\EdgeToken;
use App\Services\Abuse\AbuseReportRules;
use App\Services\Database\DatabaseExportRules;
use App\Services\Database\DatabaseExportStorage;
use App\Services\Realtime\ReverbAvailability;
use App\Services\Usage\UsageCalendar;
use App\Services\Usage\UsagePolicy;
use App\Support\System\SchedulerHeartbeat;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What `platform:health` reports: only what the control plane itself knows
 * (the host script checks units, backups, disk, and certificates). Changes no
 * platform state; at most it fills the Edge route table cache every Edge poll
 * fills too. Each check fails alone: a broken one reads `error`, and the
 * exception goes to the application log, never into the report. With
 * LOG_CHANNEL=stderr that log is the stderr of the command.
 *
 * Nothing here may put an email, IP address, token, or job payload in the
 * report: the host script forwards parts of it outside the platform.
 */
final class GetPlatformHealthAction
{
    /** A job ready for this long has no worker. */
    public const QUEUE_MAX_WAITING_SECONDS = 600;

    public const FAILED_JOBS_WINDOW_SECONDS = 3600;

    /** `platform:heartbeat` runs every minute; this allows a few late or skipped runs. */
    public const SCHEDULER_STALE_AFTER_SECONDS = 300;

    /** Urgent abuse reports named in one report, oldest first; `urgent` counts them all. */
    public const MAX_LISTED_ABUSE_REPORTS = 20;

    public function __construct(
        private readonly GetEdgeRouteTableAction $routeTable,
        private readonly EvaluateEdgeHealthAction $evaluateEdge,
        private readonly SchedulerHeartbeat $heartbeat,
        private readonly UsageCalendar $usageCalendar,
        private readonly ReverbAvailability $reverb,
        private readonly DatabaseExportStorage $databaseExports,
    ) {}

    public function handle(): PlatformHealthData
    {
        $now = now()->toImmutable()->startOfSecond();

        return new PlatformHealthData($now, [
            'agent_nodes' => $this->attempt(fn (): PlatformCheckData => $this->agentNodes($now)),
            'edges' => $this->attempt(fn (): PlatformCheckData => $this->edges($now)),
            'queue' => $this->attempt(fn (): PlatformCheckData => $this->queue($now)),
            'scheduler' => $this->attempt(fn (): PlatformCheckData => $this->scheduler($now)),
            'custom_domains' => $this->attempt(fn (): PlatformCheckData => $this->customDomains()),
            'usage_metering' => $this->attempt(fn (): PlatformCheckData => $this->usageMetering($now)),
            'realtime' => $this->attempt(fn (): PlatformCheckData => $this->realtime()),
            'abuse_reports' => $this->attempt(fn (): PlatformCheckData => $this->abuseReports()),
            'database_exports' => $this->attempt(fn (): PlatformCheckData => $this->databaseExports($now)),
        ]);
    }

    /** @param  Closure(): PlatformCheckData  $check */
    private function attempt(Closure $check): PlatformCheckData
    {
        try {
            return $check();
        } catch (Throwable $exception) {
            report($exception);

            return new PlatformCheckData(PlatformCheckStatus::Error);
        }
    }

    /**
     * Judged by the age of the last heartbeat, not by the stored `offline`
     * status: `agent:mark-offline-nodes` writes that, so it would hide an
     * offline node while the scheduler is down. A node that never sent a
     * heartbeat is still being set up, and one whose credential is revoked or
     * suspended is out of service on purpose.
     */
    private function agentNodes(CarbonImmutable $now): PlatformCheckData
    {
        $offlineAfter = (int) config('sakala.agent.offline_after_seconds');
        $threshold = $now->subSeconds($offlineAfter);
        $nodes = AgentNode::query()
            ->where('auth_status', AgentAuthStatus::Active)
            ->whereNotNull('last_seen_at')
            ->orderBy('name')
            ->get(['id', 'name', 'status', 'last_seen_at']);
        $offline = [];

        foreach ($nodes as $node) {
            if ($node->last_seen_at === null || $node->last_seen_at->greaterThanOrEqualTo($threshold)) {
                continue;
            }

            $offline[] = [
                'name' => $node->name,
                'status' => $node->status->value,
                'last_seen_at' => $node->last_seen_at->toIso8601ZuluString(),
                'last_seen_age_seconds' => $this->ageInSeconds($node->last_seen_at, $now),
            ];
        }

        return PlatformCheckData::found($offline !== [], [
            'monitored' => $nodes->count(),
            'offline_after_seconds' => $offlineAfter,
            'offline' => $offline,
        ]);
    }

    /** The rules of `edge:check-health` and the admin Edge list, judged now. */
    private function edges(CarbonImmutable $now): PlatformCheckData
    {
        $currentRevision = $this->routeTable->handle()->revision;
        $monitored = 0;
        $unhealthy = [];

        foreach (EdgeToken::query()->orderBy('name')->get() as $token) {
            $health = $this->evaluateEdge->handle($token, $currentRevision, $now);

            if ($health->healthy === null) {
                continue;
            }

            $monitored++;

            if ($health->isUnhealthy()) {
                $unhealthy[] = [
                    'name' => $token->name,
                    'reasons' => array_map(static fn (EdgeHealthReason $reason): string => $reason->value, $health->reasons),
                    'unhealthy_since' => $health->unhealthySince?->toIso8601ZuluString(),
                    'last_seen_at' => $token->last_used_at?->toIso8601ZuluString(),
                ];
            }
        }

        return PlatformCheckData::found($unhealthy !== [], [
            'monitored' => $monitored,
            'unhealthy' => $unhealthy,
        ]);
    }

    /**
     * The waiting time is only measured on the `database` queue driver, the
     * one Sakala runs with; `sync` has no queue, and others are not read.
     */
    private function queue(CarbonImmutable $now): PlatformCheckData
    {
        /** @var array{driver?: string, connection?: string|null, table?: string, retry_after?: int} $connection */
        $connection = (array) config('queue.connections.'.config('queue.default'));
        $measured = ($connection['driver'] ?? null) === 'database';
        $oldestWaiting = $measured ? $this->oldestWaitingSeconds($connection, $now) : null;
        $failed = $this->failedJobsSince($now->subSeconds(self::FAILED_JOBS_WINDOW_SECONDS));

        $status = match (true) {
            $failed > 0, $oldestWaiting !== null && $oldestWaiting > self::QUEUE_MAX_WAITING_SECONDS => PlatformCheckStatus::Problem,
            ! $measured => PlatformCheckStatus::Skipped,
            default => PlatformCheckStatus::Ok,
        };

        return new PlatformCheckData($status, [
            'oldest_waiting_seconds' => $oldestWaiting,
            'max_waiting_seconds' => self::QUEUE_MAX_WAITING_SECONDS,
            'failed_last_hour' => $failed,
        ]);
    }

    /**
     * How long the oldest job a worker could take has been ready, on any
     * queue; null when none waits. The same condition as Laravel's
     * DatabaseQueue::pop(): ready and unreserved, or reserved by a worker that
     * died. A job being worked on, or delayed, does not count.
     *
     * @param  array{connection?: string|null, table?: string, retry_after?: int}  $connection
     */
    private function oldestWaitingSeconds(array $connection, CarbonImmutable $now): ?int
    {
        $timestamp = $now->getTimestamp();
        $availableAt = DB::connection($connection['connection'] ?? null)
            ->table($connection['table'] ?? 'jobs')
            ->where(static fn (Builder $query): Builder => $query
                ->where(static fn (Builder $ready): Builder => $ready
                    ->whereNull('reserved_at')
                    ->where('available_at', '<=', $timestamp))
                ->orWhere('reserved_at', '<=', $timestamp - (int) ($connection['retry_after'] ?? 0)))
            ->min('available_at');

        return $availableAt === null ? null : max(0, $timestamp - (int) $availableAt);
    }

    /** Null when failed jobs are not kept in a database. */
    private function failedJobsSince(CarbonImmutable $since): ?int
    {
        /** @var array{driver?: string|null, database?: string|null, table?: string} $failed */
        $failed = (array) config('queue.failed');

        if (! in_array($failed['driver'] ?? null, ['database', 'database-uuids'], true)) {
            return null;
        }

        return DB::connection($failed['database'] ?? null)
            ->table($failed['table'] ?? 'failed_jobs')
            ->where('failed_at', '>=', $since)
            ->count();
    }

    /** A heartbeat that was never recorded is stale too: nothing shows the scheduler runs. */
    private function scheduler(CarbonImmutable $now): PlatformCheckData
    {
        $lastAt = $this->heartbeat->lastAt();
        $age = $lastAt === null ? null : $this->ageInSeconds($lastAt, $now);

        return PlatformCheckData::found($age === null || $age > self::SCHEDULER_STALE_AFTER_SECONDS, [
            'last_heartbeat_at' => $lastAt?->toIso8601ZuluString(),
            'age_seconds' => $age,
            'stale_after_seconds' => self::SCHEDULER_STALE_AFTER_SECONDS,
        ]);
    }

    /**
     * The verified custom domains the Edge should serve, read from its own
     * route table so both always agree; a new one may not have a certificate
     * yet. Information for the host's certificate check, never a problem by
     * itself.
     */
    private function customDomains(): PlatformCheckData
    {
        $routes = $this->routeTable->handle()->customRoutes;

        return new PlatformCheckData($routes === null ? PlatformCheckStatus::Skipped : PlatformCheckStatus::Ok, [
            'hostnames' => array_map(static fn (EdgeCustomRouteData $route): string => $route->host, $routes ?? []),
        ]);
    }

    /**
     * Hourly metric rows are kept 30 days, so metering that stands still
     * longer than that loses days for good.
     */
    private function usageMetering(CarbonImmutable $now): PlatformCheckData
    {
        $enabled = UsagePolicy::enabled();
        $behind = $enabled && $this->usageCalendar->isBehind($now);

        return new PlatformCheckData(match (true) {
            ! $enabled => PlatformCheckStatus::Skipped,
            $behind => PlatformCheckStatus::Problem,
            default => PlatformCheckStatus::Ok,
        }, [
            'usage_last_metered_day' => $this->usageCalendar->lastMeteredDay($now),
            'expected_day' => $enabled ? $this->usageCalendar->expectedDay($now) : null,
        ]);
    }

    /**
     * Asked directly: a broadcast that Reverb could not take is dropped, never
     * a failed job, so the queue check says nothing about Reverb.
     */
    private function realtime(): PlatformCheckData
    {
        if (! $this->reverb->isUsed()) {
            return new PlatformCheckData(PlatformCheckStatus::Skipped, ['reachable' => null]);
        }

        $reachable = $this->reverb->answers();

        return PlatformCheckData::found(! $reachable, ['reachable' => $reachable]);
    }

    /**
     * How maintainers hear of a phishing or malware report, or a detector's
     * finding: `problem` until an admin opens triage on each of them. Only what
     * may leave the platform: never the address, the reporter, or any text.
     */
    private function abuseReports(): PlatformCheckData
    {
        if (! AbuseReportRules::enabled()) {
            return new PlatformCheckData(PlatformCheckStatus::Skipped, ['open' => 0, 'urgent' => 0, 'urgent_reports' => []]);
        }

        $urgent = AbuseReport::query()->urgentAndNew()->count();
        $reports = AbuseReport::query()
            ->urgentAndNew()
            ->with('project:id,slug')
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(self::MAX_LISTED_ABUSE_REPORTS)
            ->get(['id', 'reference', 'category', 'source', 'project_id', 'created_at']);

        return PlatformCheckData::found($urgent > 0, [
            'open' => AbuseReport::query()->open()->count(),
            'urgent' => $urgent,
            'urgent_reports' => $reports->map(static fn (AbuseReport $report): array => [
                'id' => $report->id,
                'reference' => $report->reference,
                'category' => $report->category->value,
                'source' => $report->source->value,
                'project_slug' => $report->project?->slug,
                'received_at' => $report->created_at?->toIso8601ZuluString(),
            ])->values()->all(),
        ]);
    }

    /**
     * Files with the contents of a database must be gone after their
     * lifetime. One that is not, although three layers delete them, or a
     * bucket nobody can look into, is a problem also while exports are off.
     * Skipped until the operator set the bucket up.
     */
    private function databaseExports(CarbonImmutable $now): PlatformCheckData
    {
        if (! DatabaseExportStorage::isConfigured()) {
            return new PlatformCheckData(PlatformCheckStatus::Skipped, ['readable' => null, 'files' => null, 'overdue' => null]);
        }

        try {
            $keys = $this->databaseExports->keys();
        } catch (Throwable $exception) {
            report($exception);

            return new PlatformCheckData(PlatformCheckStatus::Problem, ['readable' => false, 'files' => null, 'overdue' => null]);
        }

        $deadline = $now->subHours(DatabaseExportRules::OVERDUE_HOURS)->getTimestamp();
        // A name the API never gives has no lifetime, so it is overdue at once.
        $overdue = count(array_filter($keys, static fn (string $key): bool => (DatabaseExportStorage::expiryOf($key) ?? 0) < $deadline));

        return PlatformCheckData::found($overdue > 0, ['readable' => true, 'files' => count($keys), 'overdue' => $overdue]);
    }

    private function ageInSeconds(CarbonImmutable $moment, CarbonImmutable $now): int
    {
        return max(0, $now->getTimestamp() - $moment->getTimestamp());
    }
}
