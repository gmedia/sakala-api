<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Data\Auth\AccountExportData;
use App\Enums\WorkspaceRole;
use App\Models\AbuseReport;
use App\Models\Deployment;
use App\Models\EnvironmentVariable;
use App\Models\ManagedDatabase;
use App\Models\PersonalAccessToken;
use App\Models\Project;
use App\Models\ProjectUsageDay;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceUsageDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * Collects the account's own data, its personal workspace's projects and its
 * workspace memberships included, newest first, with a cap per collection that
 * the export reports when it is reached. Projects still inside their deletion
 * window count: the data exists, so the person may have a copy of it.
 */
final class ExportAccountDataAction
{
    public function handle(User $user): AccountExportData
    {
        $max = (int) config('sakala.account.export_max_items');
        $user->load([
            'legalAcceptances',
            'oauthAccounts',
            'twoFactor',
            'githubInstallations',
            'institutionVerifications',
            'campusInvitation',
            // Learn (ADR-026): the account's own places in classes, with its own
            // submissions and their checks (at most 20 per submission are kept),
            // and the classes it teaches or mentors, without their participants.
            'classroomEnrollments.classroom:id,name',
            'classroomEnrollments.submissions' => fn ($submissions) => $submissions->orderBy('created_at')->orderBy('id'),
            'classroomEnrollments.submissions.assignment:id,title,due_at',
            'classroomEnrollments.submissions.checks' => fn ($checks) => $checks->orderBy('id'),
            'classroomStaff.classroom:id,name,host_workspace_id,status,ends_at',
        ]);

        // The personal workspace's projects. Team projects belong to the team.
        $user->load('workspaces');
        $personalId = $user->personalWorkspace()->value('id');
        // Never `workspace_id IS NULL`: those are other accounts' ownerless rows.
        $projects = $personalId === null
            ? new Collection
            : Project::withTrashed()->where('workspace_id', $personalId)->latest('id')->limit($max + 1)->get();
        $projectIds = $projects->pluck('id')->all();
        // Names and sizes only: what a database holds is downloaded on its own page.
        $databases = $personalId === null
            ? new Collection
            : ManagedDatabase::query()->where('workspace_id', $personalId)->latest('id')->limit($max + 1)->get();
        $deployments = Deployment::query()->whereIn('project_id', $projectIds)->latest('id')->limit($max + 1)->get();
        $variables = EnvironmentVariable::query()->whereIn('project_id', $projectIds)->latest('id')->limit($max + 1)->get();
        $notifications = $user->notifications()->latest()->limit($max + 1)->get();
        $feedback = $user->feedbacks()->latest()->limit($max + 1)->get();
        // The account's own appeals, never a report about its projects: that one exists could reveal who sent it.
        $appeals = AbuseReport::query()->where('appellant_id', $user->id)->latest('created_at')->orderByDesc('id')->limit($max + 1)->get();
        // Personal access tokens (api #130): metadata only, never the hash.
        $apiTokens = PersonalAccessToken::query()->ownedBy($user)->with('workspace:id,name')->latest('created_at')->orderByDesc('id')->limit($max + 1)->get();

        // Metered usage (docs/USAGE_METERING.md), whether or not metering is on
        // now: what is stored is exported. The class staff of a seat may read
        // its usage, but it is its participant's data, so only the owner's
        // export has it. A team's projects belong to the team, as above.
        $isOwnSeat = static fn (Workspace $workspace): bool => $workspace->isClassSeat() && $workspace->membership?->role === WorkspaceRole::Owner;
        // Nor from the export while a team waits for this account's second factor.
        $closedIds = $user->workspaceMemberships()->awaitingTwoFactor()->pluck('workspace_id');
        $workspaceUsageDays = WorkspaceUsageDay::query()
            ->whereIn('workspace_id', $user->workspaces->filter(static fn (Workspace $workspace): bool => ! $workspace->isClassSeat() || $isOwnSeat($workspace))->modelKeys())
            ->whereNotIn('workspace_id', $closedIds)
            ->orderByDesc('day')->orderBy('workspace_id')->limit($max + 1)->get();
        $projectUsageDays = ProjectUsageDay::query()
            ->whereIn('workspace_id', $user->workspaces->filter(static fn (Workspace $workspace): bool => $workspace->id === $personalId || $isOwnSeat($workspace))->modelKeys())
            ->orderByDesc('day')->orderBy('project_id')->limit($max + 1)->get();

        $truncated = array_keys(array_filter([
            'projects' => $projects->count() > $max,
            'databases' => $databases->count() > $max,
            'deployments' => $deployments->count() > $max,
            'environment_variables' => $variables->count() > $max,
            'notifications' => $notifications->count() > $max,
            'feedback' => $feedback->count() > $max,
            'suspension_appeals' => $appeals->count() > $max,
            'api_tokens' => $apiTokens->count() > $max,
            'workspace_usage_days' => $workspaceUsageDays->count() > $max,
            'project_usage_days' => $projectUsageDays->count() > $max,
        ]));

        return new AccountExportData(
            exportedAt: CarbonImmutable::now(),
            user: $user,
            projects: $projects->take($max),
            databases: $databases->take($max),
            deployments: $deployments->take($max),
            environmentVariables: $variables->take($max),
            notifications: $notifications->take($max),
            feedback: $feedback->take($max),
            suspensionAppeals: $appeals->take($max),
            apiTokens: $apiTokens->take($max),
            workspaceUsageDays: $workspaceUsageDays->take($max),
            projectUsageDays: $projectUsageDays->take($max),
            maxItems: $max,
            truncated: $truncated,
        );
    }
}
