<?php

declare(strict_types=1);

namespace App\Actions\Project;

use App\Actions\Admin\CreateSleepProjectCommandAction;
use App\Data\Project\IdleWindowData;
use App\Enums\AgentAuthStatus;
use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\AgentNodeStatus;
use App\Enums\DeploymentStatus;
use App\Enums\ProjectStatus;
use App\Enums\RuntimeStatus;
use App\Enums\ServingMode;
use App\Enums\WorkspaceType;
use App\Models\AgentCommand;
use App\Models\AgentNode;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\LimitProfile;
use App\Models\Project;
use App\Models\Workspace;
use App\Services\Runtime\IdleSleepBackoffService;
use App\Services\Runtime\PilotRuntimeLimitService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Put running projects to sleep after their workspace's idle window without a
 * request (ADR-015), so a quiet project gives its container slot back. The
 * window comes from the workspace's limit profile or, without one, from
 * `sakala.project.idle_sleep_minutes` (see PilotRuntimeLimitService). A window
 * of 0 never sleeps, so the sweep does nothing until some window is positive.
 *
 * Only nodes that advertise `idle-sleep` and whose last heartbeat carried a
 * traffic list take part: without that list nobody knows whether a project is
 * idle, and a project must never look idle for lack of data. A project is idle
 * when its last request, its active deployment's completion, and its last wake
 * or restart are all older than the window.
 *
 * A failed idle sleep is asked again later, and later each time, up to once a
 * day (IdleSleepBackoffService). When the node reported the container missing,
 * the sweep stops asking until the deployment changes or a wake or restart of
 * it succeeds.
 */
final class SleepIdleProjectsAction
{
    /** Node capability of agents that report `metadata.workloads.traffic` and can sleep a project. */
    public const CAPABILITY = 'idle-sleep';

    /** `actor_id` of the SleepProject commands and audit events of this sweep. */
    public const ACTOR_ID = 'scheduler:sleep-idle';

    private const BATCH_SIZE = 100;

    public function __construct(
        private readonly CreateSleepProjectCommandAction $createSleepCommand,
        private readonly PilotRuntimeLimitService $limits,
        private readonly IdleSleepBackoffService $backoff,
    ) {}

    /** Whether any workspace has a positive idle window. */
    public function enabled(): bool
    {
        return $this->windows(CarbonImmutable::now()) !== [];
    }

    /**
     * @return int The number of SleepProject commands created.
     */
    public function handle(): int
    {
        $now = CarbonImmutable::now();
        $windows = $this->windows($now);

        if ($windows === []) {
            return 0;
        }

        $nodeIds = $this->nodesReportingTraffic();

        if ($nodeIds === []) {
            return 0;
        }

        $created = 0;

        foreach ($windows as $window) {
            $this->idleProjects(Project::query(), $nodeIds, $window)
                ->select(['projects.id', 'projects.active_deployment_id'])
                ->chunkById(self::BATCH_SIZE, function (Collection $projects) use ($nodeIds, $window, $now, &$created): void {
                    $created += $this->sleepBatch($projects, $nodeIds, $window, $now);
                }, 'projects.id', 'id');
        }

        return $created;
    }

    /**
     * Ask each project of one batch to sleep, except those still waiting after
     * failed idle sleeps, which one query finds for the whole batch.
     *
     * @param  Collection<int, Project>  $projects
     * @param  list<string>  $nodeIds
     */
    private function sleepBatch(Collection $projects, array $nodeIds, IdleWindowData $window, CarbonImmutable $now): int
    {
        /** @var list<string> $deploymentIds */
        $deploymentIds = $projects->pluck('active_deployment_id')->filter()->values()->all();
        $waiting = array_flip($this->backoff->waitingDeploymentIds($deploymentIds, $window->minutes, $now));
        $created = 0;

        foreach ($projects as $project) {
            if (isset($waiting[$project->active_deployment_id])) {
                continue;
            }

            try {
                $created += $this->sleep($project->id, $nodeIds, $window) ? 1 : 0;
            } catch (Throwable $exception) {
                // One project must not keep the others awake.
                report($exception);
            }
        }

        return $created;
    }

    /**
     * Positive idle windows, each with the workspaces it applies to: the
     * profiles that resolve to it, and workspaces without a profile when the
     * global setting does.
     *
     * @return list<IdleWindowData>
     */
    private function windows(CarbonImmutable $now): array
    {
        /** @var array<int, array{profile_ids: list<string>, unprofiled: bool, seat_profile_ids: list<string>, unprofiled_seats: bool}> $byMinutes */
        $byMinutes = [];
        $empty = ['profile_ids' => [], 'unprofiled' => false, 'seat_profile_ids' => [], 'unprofiled_seats' => false];
        $global = $this->limits->idleSleepMinutesFor(null);
        // Class seat windows only while class seats exist (ADR-026), so an
        // installation without Learn still reports the sweep as off.
        $hasSeats = Workspace::query()->where('type', WorkspaceType::ClassSeat->value)->exists();
        $seatDefault = $hasSeats ? $this->limits->classSeatIdleSleepMinutesFor(null) : 0;

        if ($global > 0) {
            $byMinutes[$global] = [...$empty, 'unprofiled' => true];
        }

        if ($seatDefault > 0) {
            $byMinutes[$seatDefault] ??= $empty;
            $byMinutes[$seatDefault]['unprofiled_seats'] = true;
        }

        foreach (LimitProfile::query()->get(['id', 'idle_sleep_minutes']) as $profile) {
            $minutes = $this->limits->idleSleepMinutesFor($profile);

            if ($minutes > 0) {
                $byMinutes[$minutes] ??= $empty;
                $byMinutes[$minutes]['profile_ids'][] = $profile->id;
            }

            $seatMinutes = $hasSeats ? $this->limits->classSeatIdleSleepMinutesFor($profile) : 0;

            if ($seatMinutes > 0) {
                $byMinutes[$seatMinutes] ??= $empty;
                $byMinutes[$seatMinutes]['seat_profile_ids'][] = $profile->id;
            }
        }

        $windows = [];

        foreach ($byMinutes as $minutes => $workspaces) {
            $windows[] = new IdleWindowData(
                minutes: $minutes,
                cutoff: $now->subMinutes($minutes),
                profileIds: $workspaces['profile_ids'],
                unprofiled: $workspaces['unprofiled'],
                seatProfileIds: $workspaces['seat_profile_ids'],
                unprofiledSeats: $workspaces['unprofiled_seats'],
            );
        }

        return $windows;
    }

    /**
     * @param  list<string>  $nodeIds
     */
    private function sleep(string $projectId, array $nodeIds, IdleWindowData $window): bool
    {
        return DB::transaction(function () use ($projectId, $nodeIds, $window): bool {
            // Asked again under the lock: a request, a deploy, or a command may
            // have arrived since the list was read.
            /** @var Project|null $project */
            $project = $this->idleProjects(Project::query()->whereKey($projectId), $nodeIds, $window)
                ->lockForUpdate()
                ->first();

            if ($project === null) {
                return false;
            }

            /** @var Deployment $deployment */
            $deployment = Deployment::query()->findOrFail($project->active_deployment_id);

            $command = $this->createSleepCommand->handle(
                deployment: $deployment,
                reason: AgentCommand::IDLE_SLEEP_REASON,
                idempotencyKey: "idle-sleep:{$project->id}:{$deployment->id}:".$window->cutoff->format('YmdHi'),
                systemActorId: self::ACTOR_ID,
            );

            if (! $command->wasRecentlyCreated) {
                return false;
            }

            AuditEvent::create([
                'actor_type' => AuditEvent::SYSTEM_ACTOR_TYPE,
                'actor_id' => self::ACTOR_ID,
                'action' => 'project.idle_sleep_requested',
                'subject_type' => Project::class,
                'subject_id' => $project->id,
                'metadata' => [
                    'command_id' => $command->id,
                    'deployment_id' => $deployment->id,
                    'agent_node_id' => $deployment->agent_node_id,
                    'idle_sleep_minutes' => $window->minutes,
                    'last_request_at' => $project->last_request_at?->toISOString(),
                ],
            ]);

            return true;
        });
    }

    /**
     * @param  Builder<Project>  $query
     * @param  list<string>  $nodeIds
     * @return Builder<Project>
     */
    private function idleProjects(Builder $query, array $nodeIds, IdleWindowData $window): Builder
    {
        $cutoff = $window->cutoff;

        return $query
            ->where('runtime_status', RuntimeStatus::Running)
            ->where('status', '!=', ProjectStatus::Suspended)
            ->whereNotNull('active_deployment_id')
            ->whereHas('workspace', fn (Builder $workspace) => $workspace->where(fn (Builder $query) => $query
                ->where(fn (Builder $others) => $others
                    ->where('type', '!=', WorkspaceType::ClassSeat->value)
                    ->where(fn (Builder $profiles) => $profiles
                        ->whereIn('limit_profile_id', $window->profileIds)
                        ->when($window->unprofiled, fn (Builder $query) => $query->orWhereNull('limit_profile_id'))))
                ->orWhere(fn (Builder $seats) => $seats
                    ->where('type', WorkspaceType::ClassSeat->value)
                    ->where(fn (Builder $profiles) => $profiles
                        ->whereIn('limit_profile_id', $window->seatProfileIds)
                        ->when($window->unprofiledSeats, fn (Builder $query) => $query->orWhereNull('limit_profile_id'))))))
            ->where(fn (Builder $query) => $query
                ->whereNull('last_request_at')
                ->orWhere('last_request_at', '<', $cutoff))
            ->whereHas('activeDeployment', fn (Builder $deployment) => $deployment
                ->where('status', DeploymentStatus::Succeeded)
                // A site served as files runs no container: nothing to sleep,
                // and the node refuses with `static_files_never_sleep`.
                ->where('serving_mode', '!=', ServingMode::Files)
                ->whereIn('agent_node_id', $nodeIds)
                ->whereNotNull('finished_at')
                ->where('finished_at', '<', $cutoff))
            ->whereDoesntHave('deployments', fn (Builder $deployments) => $deployments->active())
            // The node said the container is not there: asking again every
            // window would only fail again (IdleSleepBackoffService).
            ->idleSleepBlocked(false)
            // A project with a lifecycle command open is already changing.
            ->whereDoesntHave('agentCommands', fn (Builder $commands) => $commands
                ->open()
                ->whereIn('type', AgentCommandType::projectLifecycleCases()))
            // A wake or restart counts as activity, or a project woken by its
            // console button would fall asleep again on the next sweep.
            ->whereDoesntHave('agentCommands', fn (Builder $commands) => $commands
                ->whereIn('type', [AgentCommandType::WakeProject, AgentCommandType::RestartProject])
                ->where('status', AgentCommandStatus::Succeeded)
                ->where('completed_at', '>=', $cutoff));
    }

    /**
     * Nodes able to sleep a project whose last heartbeat said how recently each
     * workload served a request. An offline node's last list is stale.
     *
     * @return list<string>
     */
    private function nodesReportingTraffic(): array
    {
        return array_values(AgentNode::query()
            ->where('auth_status', AgentAuthStatus::Active)
            ->where('status', '!=', AgentNodeStatus::Offline)
            ->get(['id', 'capabilities', 'metadata'])
            ->filter(static fn (AgentNode $node): bool => $node->hasCapability(self::CAPABILITY)
                && is_array(data_get($node->metadata, 'workloads.traffic')))
            ->map(static fn (AgentNode $node): string => $node->id)
            ->all());
    }
}
