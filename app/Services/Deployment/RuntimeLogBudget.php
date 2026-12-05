<?php

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Data\Deployment\RuntimeLogAdmissionData;
use App\Models\ProjectRuntimeLogDay;

/**
 * The daily budget of a project's runtime lines while runtime log search is
 * on: RuntimeLogPolicy::dailyBytes() per UTC day, counted apart from the
 * deploy command's lifetime budget. A line that does not fit is acknowledged
 * and dropped, never refused: the agent latches its reporter on a 422, and
 * its acknowledgement cannot grow a field. Once one line did not fit, every
 * later line of that day is dropped too, so the stored log ends where the
 * notice line says it does.
 *
 * Runs inside the log ingest transaction: the day row is upserted, then
 * locked, so two reports of one project cannot both spend the last bytes.
 */
final class RuntimeLogBudget
{
    public function __construct(
        private readonly RuntimeLogPolicy $policy,
    ) {}

    /** @param  list<int>  $sizes  Bytes of each runtime line, in report order. */
    public function admit(string $projectId, array $sizes): RuntimeLogAdmissionData
    {
        $usage = $this->lockedUsage($projectId, $this->policy->day());
        $limit = $this->policy->dailyBytes();
        $capped = $usage->cap_noticed_at !== null;
        $noticeDue = false;
        $admitted = [];
        $bytes = 0;
        $lines = 0;
        $droppedBytes = 0;
        $droppedLines = 0;

        foreach ($sizes as $size) {
            if (! $capped && $usage->bytes + $bytes + $size <= $limit) {
                $admitted[] = true;
                $bytes += $size;
                $lines++;

                continue;
            }

            if (! $capped) {
                $capped = true;
                $noticeDue = true;
            }

            $admitted[] = false;
            $droppedBytes += $size;
            $droppedLines++;
        }

        $usage->forceFill([
            'bytes' => $usage->bytes + $bytes,
            'lines' => $usage->lines + $lines,
            'dropped_bytes' => $usage->dropped_bytes + $droppedBytes,
            'dropped_lines' => $usage->dropped_lines + $droppedLines,
            'cap_noticed_at' => $noticeDue ? now() : $usage->cap_noticed_at,
        ])->save();

        return new RuntimeLogAdmissionData($admitted, $noticeDue);
    }

    /** Today's usage of a project, or null before its first runtime line of the day. */
    public function today(string $projectId): ?ProjectRuntimeLogDay
    {
        return ProjectRuntimeLogDay::query()
            ->where('project_id', $projectId)
            ->where('day', $this->policy->day())
            ->first();
    }

    private function lockedUsage(string $projectId, string $day): ProjectRuntimeLogDay
    {
        $now = now();

        ProjectRuntimeLogDay::query()->insertOrIgnore([
            'project_id' => $projectId,
            'day' => $day,
            'bytes' => 0,
            'lines' => 0,
            'dropped_lines' => 0,
            'dropped_bytes' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return ProjectRuntimeLogDay::query()
            ->where('project_id', $projectId)
            ->where('day', $day)
            ->lockForUpdate()
            ->firstOrFail();
    }
}
