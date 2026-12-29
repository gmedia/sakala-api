<?php

declare(strict_types=1);

namespace App\Data\Auth;

use App\Models\AbuseReport;
use App\Models\Deployment;
use App\Models\EnvironmentVariable;
use App\Models\Feedback;
use App\Models\ManagedDatabase;
use App\Models\PersonalAccessToken;
use App\Models\Project;
use App\Models\ProjectUsageDay;
use App\Models\User;
use App\Models\WorkspaceUsageDay;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;

final readonly class AccountExportData
{
    /**
     * @param  Collection<int, Project>  $projects
     * @param  Collection<int, ManagedDatabase>  $databases
     * @param  Collection<int, Deployment>  $deployments
     * @param  Collection<int, EnvironmentVariable>  $environmentVariables
     * @param  Collection<int, DatabaseNotification>  $notifications
     * @param  Collection<int, Feedback>  $feedback
     * @param  Collection<int, AbuseReport>  $suspensionAppeals
     * @param  Collection<int, PersonalAccessToken>  $apiTokens
     * @param  Collection<int, WorkspaceUsageDay>  $workspaceUsageDays
     * @param  Collection<int, ProjectUsageDay>  $projectUsageDays
     * @param  list<string>  $truncated
     */
    public function __construct(
        public CarbonImmutable $exportedAt,
        public User $user,
        public Collection $projects,
        public Collection $databases,
        public Collection $deployments,
        public Collection $environmentVariables,
        public Collection $notifications,
        public Collection $feedback,
        public Collection $suspensionAppeals,
        public Collection $apiTokens,
        public Collection $workspaceUsageDays,
        public Collection $projectUsageDays,
        public int $maxItems,
        public array $truncated,
    ) {}
}
