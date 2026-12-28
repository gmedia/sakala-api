<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Abuse;

use App\Data\Abuse\AbuseReportDetailData;
use App\Enums\AbuseDetectorRule;
use App\Enums\AbuseReportSeverity;
use App\Enums\AbuseReportSource;
use App\Enums\AppealDecision;
use App\Models\AbuseReportEvent;
use App\Models\AuditEvent;
use App\Models\ManagedBucket;
use App\Models\ManagedValkey;
use App\Models\Project;
use App\Models\ProjectDomain;
use App\Services\Abuse\SuspensionAppeals;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One abuse report with its timeline and what the actions on it can reach.
 * The only response that names the reporter; admins only.
 *
 * @property AbuseReportDetailData $resource
 */
final class AbuseReportDetailResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $report = $this->resource->report;
        $workspace = $report->project?->workspace;

        return [
            'report' => new AbuseReportResource($report),
            /** Text from a stranger; show it as text. */
            'description' => $report->description,
            /**
             * Never copy these into a reason: the project's people read it.
             *
             * @var array{name: string|null, email: string|null}
             */
            'reporter' => [
                'name' => $report->reporter_name,
                'email' => $report->reporter_email,
            ],
            /**
             * What a detector measured; null for a person's report. `minutes` is oldest first, at most 60. For
             * `cpu_sustained` a minute has only `ended_at` and `cpu_percent_of_limit`; the keys `container` and
             * `had_requests` exist only there, and `top_dst_ports` only for the other rules.
             *
             * @var array{rule: AbuseDetectorRule, severity: AbuseReportSeverity, thresholds: array<string, int>, peak: array<string, int>, top_dst_ports?: list<array{protocol: string, port: int, new_conns: int}>, container?: array{deployment_id: string, process: string, replica: int, cpu_limit_millis: int|null}, had_requests?: bool, minutes: list<array{ended_at: string, cpu_percent_of_limit?: int, observed_seconds?: int, lost_events?: int|null, containers?: int, new_conns?: int, distinct_dst_ips?: int, distinct_dst_pairs?: int, distinct_dst_ports?: int, off_web_pairs?: int, distinct_capped?: bool}>}|null
             */
            'evidence' => $report->evidence,
            /**
             * A draft in Indonesian for the category, to edit before suspending.
             *
             * @var string
             */
            'reason_template' => $report->category->reasonTemplate(),
            /**
             * Only for `source` `appeal`: `description` is what the appellant wrote, and `resolution` what they were
             * answered. `suspended_by_you` is true when you made the suspension; another maintainer should decide then,
             * if there is one. `suspension.automatic` is true when a detector made it.
             *
             * @var array{appellant: array{id: int, name: string}|null, decision: AppealDecision|null, suspension: array{reason: string, suspended_at: string|null, suspended_by: array{id: int, name: string}|null, automatic: bool}|null, suspended_by_you: bool}|null
             */
            'appeal' => $report->source === AbuseReportSource::Appeal ? [
                'appellant' => AbuseReportResource::person($report->appellant),
                'decision' => $report->appeal_decision,
                'suspension' => $report->suspension === null ? null : [
                    'reason' => $report->suspension->reason,
                    'suspended_at' => $report->suspension->created_at?->toAtomString(),
                    'suspended_by' => AbuseReportResource::person($this->resource->suspender),
                    'automatic' => $report->suspension->actor_type === AuditEvent::SYSTEM_ACTOR_TYPE,
                ],
                'suspended_by_you' => $request->user() !== null && SuspensionAppeals::suspendedBy($report->suspension, $request->user()),
            ] : null,
            /** The admins' note when it was closed; for an appeal, the answer the project's people read. */
            'resolution' => $report->resolution,
            /** @var array{id: int, name: string}|null */
            'resolved_by' => AbuseReportResource::person($report->resolver),
            'duplicate_of' => $report->original === null ? null : ['id' => $report->original->id, 'reference' => $report->original->reference],
            'workspace' => $workspace === null ? null : ['id' => $workspace->id, 'name' => $workspace->name, 'type' => $workspace->type->value],
            /**
             * Owners of the project's workspace. `projects` is what `suspend-owner-projects` covers for that account:
             * every project in every workspace it owns, including teams that have other owners too.
             *
             * @var list<array{id: int, name: string, username: string|null, projects: list<array{id: string, name: string, slug: string, status: string, workspace: array{id: string, name: string, type: string}|null}>}>
             */
            'owners' => array_map(static fn (array $owner): array => [
                'id' => $owner['user']->id,
                'name' => $owner['user']->name,
                'username' => $owner['user']->username,
                'projects' => $owner['projects']->map(static fn (Project $project): array => [
                    'id' => $project->id,
                    'name' => $project->name,
                    'slug' => $project->slug,
                    'status' => $project->status->value,
                    'workspace' => $project->workspace === null ? null : [
                        'id' => $project->workspace->id,
                        'name' => $project->workspace->name,
                        'type' => $project->workspace->type->value,
                    ],
                ])->values()->all(),
            ], $this->resource->owners),
            /**
             * Custom domains of the project, for `disable-domain`.
             *
             * @var list<array{id: string, hostname: string, status: string, admin_disabled: bool}>
             */
            'domains' => ($report->project->domains ?? collect())->map(static fn (ProjectDomain $domain): array => [
                'id' => $domain->id,
                'hostname' => $domain->hostname,
                'status' => $domain->status->value,
                'admin_disabled' => $domain->admin_disabled_at !== null,
            ])->values()->all(),
            /**
             * Buckets of the project's workspace, for `lock-bucket`; only a `ready` one can be locked.
             *
             * @var list<array{id: string, name: string, status: string}>
             */
            'buckets' => ($workspace->buckets ?? collect())->map(static fn (ManagedBucket $bucket): array => [
                'id' => $bucket->id,
                'name' => $bucket->name,
                'status' => $bucket->status->value,
            ])->values()->all(),
            /**
             * Valkey stores of the project's workspace, for `lock-valkey`; only a `ready` one can be locked.
             *
             * @var list<array{id: string, name: string, status: string}>
             */
            'valkeys' => ($workspace->valkeys ?? collect())->map(static fn (ManagedValkey $valkey): array => [
                'id' => $valkey->id,
                'name' => $valkey->name,
                'status' => $valkey->status->value,
            ])->values()->all(),
            /**
             * Oldest first. `actor` is null for the public form and for what a detector did.
             */
            'events' => $report->events->map(static fn (AbuseReportEvent $event): array => [
                'id' => $event->id,
                'type' => $event->type,
                'actor' => AbuseReportResource::person($event->actor),
                'note' => $event->note,
                'metadata' => $event->metadata,
                'created_at' => $event->created_at->toAtomString(),
            ])->values()->all(),
        ];
    }
}
