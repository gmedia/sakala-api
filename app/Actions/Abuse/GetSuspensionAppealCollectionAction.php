<?php

declare(strict_types=1);

namespace App\Actions\Abuse;

use App\Enums\AbuseReportSource;
use App\Models\AbuseReport;
use App\Models\Project;
use Illuminate\Database\Eloquent\Collection;

/** The appeals of a project, newest first, also of earlier suspensions. */
final class GetSuspensionAppealCollectionAction
{
    private const MAX_APPEALS = 20;

    /** @return Collection<int, AbuseReport> */
    public function handle(Project $project): Collection
    {
        return AbuseReport::query()
            ->where('project_id', $project->id)
            ->where('source', AbuseReportSource::Appeal)
            ->with(['appellant:id,name', 'suspension'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::MAX_APPEALS)
            ->get();
    }
}
