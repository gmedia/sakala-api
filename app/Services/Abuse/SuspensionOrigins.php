<?php

declare(strict_types=1);

namespace App\Services\Abuse;

use App\Enums\AbuseReportEventType;
use App\Enums\AbuseReportSource;
use App\Models\AbuseReport;
use App\Models\AbuseReportEvent;
use Illuminate\Database\Eloquent\Collection;

/** Which reports a suspension came from, and so whose reporters its texts may not name. */
final class SuspensionOrigins
{
    /**
     * The report a suspension was made from: the one about the project, or the
     * one behind "suspend all projects of this owner". An admin may suspend
     * from an appeal too; then what was behind that appeal follows it.
     *
     * @return Collection<int, AbuseReport>
     */
    public function of(int $suspensionId): Collection
    {
        /** @var Collection<int, AbuseReport> $found */
        $found = new Collection;
        $suspensionIds = [$suspensionId];

        while ($suspensionIds !== []) {
            $reports = AbuseReport::query()
                ->whereIn('id', AbuseReportEvent::query()
                    ->select('abuse_report_id')
                    ->where('type', AbuseReportEventType::ProjectSuspended)
                    ->whereIn('metadata->project_control_request_id', $suspensionIds))
                ->whereKeyNot($found->modelKeys())
                ->orderBy('id')
                ->get();

            $found = $found->concat($reports);
            $suspensionIds = array_values($reports
                ->where('source', AbuseReportSource::Appeal)
                ->pluck('project_control_request_id')
                ->filter()
                ->all());
        }

        return $found;
    }

    /**
     * The report itself and, for an appeal, what led to the suspension it is about.
     *
     * @return Collection<int, AbuseReport>
     */
    public function behind(AbuseReport $report): Collection
    {
        $origins = $report->source === AbuseReportSource::Appeal && $report->project_control_request_id !== null
            ? $this->of($report->project_control_request_id)
            : new Collection;

        return $origins->prepend($report);
    }
}
