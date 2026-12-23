<?php

declare(strict_types=1);

namespace App\Data\Abuse;

use App\Models\AbuseReport;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Collection;

/** A report with what an admin needs to decide about it. */
final readonly class AbuseReportDetailData
{
    /** @param  list<array{user: User, projects: Collection<int, Project>}>  $owners The owners of the project's workspace, each with every project "suspend all of this owner" covers. */
    public function __construct(
        public AbuseReport $report,
        public array $owners,
        /** Who made the suspension an appeal is against; null for a report, or once that account is gone. */
        public ?User $suspender,
    ) {}
}
