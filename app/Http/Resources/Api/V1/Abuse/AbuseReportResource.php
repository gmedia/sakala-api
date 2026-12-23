<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Abuse;

use App\Models\AbuseReport;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An abuse report in the admin list. Admins only: nothing here may reach the
 * people of the project.
 *
 * @mixin AbuseReport
 *
 * @property AbuseReport $resource
 */
final class AbuseReportResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $report = $this->resource;
        $project = $report->project;

        return [
            'id' => $report->id,
            /** The number the reporter was given. */
            'reference' => $report->reference,
            'source' => $report->source,
            'category' => $report->category,
            'status' => $report->status,
            'severity' => $report->severity,
            /** Text from a stranger. Show it as text, never as a link that opens in the admin's browser. */
            'target_url' => $report->target_url,
            'target_host' => $report->target_host,
            /** Null when the address belongs to no project, or the project is deleted. */
            'project' => $project === null ? null : [
                'id' => $project->id,
                'name' => $project->name,
                'slug' => $project->slug,
                'status' => $project->status,
            ],
            /** The workspace that had the project when it was matched; it may be gone. */
            'workspace_id' => $report->workspace_id,
            /** How often a detector found it; 1 for a person's report. */
            'occurrences' => $report->occurrences,
            'first_seen_at' => $report->first_seen_at->toAtomString(),
            'last_seen_at' => $report->last_seen_at->toAtomString(),
            /** Whether the reporter left an address or a name; the detail has them. */
            'has_reporter_contact' => $report->reporter_email !== null || $report->reporter_name !== null,
            /** @var array{id: int, name: string}|null */
            'assigned_to' => self::person($report->assignee),
            'resolved_at' => $report->resolved_at?->toAtomString(),
            'created_at' => $report->created_at?->toAtomString(),
        ];
    }

    /** @return array{id: int, name: string}|null */
    public static function person(?User $person): ?array
    {
        return $person === null ? null : ['id' => $person->id, 'name' => $person->name];
    }
}
