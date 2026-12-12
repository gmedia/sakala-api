<?php

declare(strict_types=1);

namespace App\Services\Learn;

use App\Actions\Admin\CreateSleepProjectCommandAction;
use App\Enums\AgentCommandType;
use App\Enums\ProjectStatus;
use App\Enums\RuntimeStatus;
use App\Enums\ServingMode;
use App\Models\AgentCommand;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;

/**
 * Puts the running projects of class seats to sleep when their class ends or
 * their participant is removed (ADR-026, slice A5), through the existing
 * SleepProject command.
 *
 * The command is an idle sleep (`request_context.reason` `idle`, a system
 * actor), not a suspension: the project keeps its active deployment and
 * reads `sleeping`, the node serves its waking page, and a visit or the
 * console wakes it again under the class's container limit, so staff can
 * still review it. Only the actor ID (SLEEP_ACTOR_ID) and the audit event
 * (`project.classroom_sleep_requested`, with `reason`) tell it apart from the
 * idle sweep. A project woken afterwards falls asleep again through the idle
 * sweep, after the seat's idle window.
 *
 * Runs inside the caller's transaction, which holds the class row: projects
 * are locked after it, in ID order (the order users, workspaces, classrooms,
 * limit_profiles, projects). A project with a lifecycle command already open
 * is changing anyway and is left alone; one deploying now runs and falls
 * asleep with the idle sweep. The idempotency key makes a repeat a no-op.
 */
final class ClassSeatSleeper
{
    /** `actor_id` of the SleepProject commands and audit events. */
    public const SLEEP_ACTOR_ID = 'learn:classroom-sleep';

    /** Audit `reason`: the class ended. */
    public const REASON_CLASSROOM_ENDED = 'classroom_ended';

    /** Audit `reason`: a teacher removed the seat's participant. */
    public const REASON_PARTICIPANT_REMOVED = 'participant_removed';

    public function __construct(
        private readonly CreateSleepProjectCommandAction $createSleepCommand,
    ) {}

    /**
     * @param  list<string>  $seatIds
     * @return int SleepProject commands created.
     */
    public function sleep(array $seatIds, string $reason, string $subjectId): int
    {
        if ($seatIds === []) {
            return 0;
        }

        $projects = $this->running(Project::query()->whereIn('workspace_id', $seatIds))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $created = 0;

        foreach ($projects as $project) {
            /** @var Deployment|null $deployment */
            $deployment = Deployment::query()->find($project->active_deployment_id);

            if ($deployment?->agent_node_id === null) {
                continue;
            }

            $command = $this->createSleepCommand->handle(
                deployment: $deployment,
                reason: AgentCommand::IDLE_SLEEP_REASON,
                idempotencyKey: "classroom-sleep:{$subjectId}:{$project->id}:{$deployment->id}",
                systemActorId: self::SLEEP_ACTOR_ID,
            );

            if (! $command->wasRecentlyCreated) {
                continue;
            }

            AuditEvent::create([
                'actor_type' => AuditEvent::SYSTEM_ACTOR_TYPE,
                'actor_id' => self::SLEEP_ACTOR_ID,
                'action' => 'project.classroom_sleep_requested',
                'subject_type' => Project::class,
                'subject_id' => $project->id,
                'metadata' => [
                    'command_id' => $command->id,
                    'deployment_id' => $deployment->id,
                    'agent_node_id' => $deployment->agent_node_id,
                    'reason' => $reason,
                ],
            ]);

            $created++;
        }

        return $created;
    }

    /**
     * Projects that serve now and are not already changing. A site served as
     * files runs no container, so it holds no class slot and the node would
     * refuse the sleep (`static_files_never_sleep`).
     *
     * @param  Builder<Project>  $query
     * @return Builder<Project>
     */
    private function running(Builder $query): Builder
    {
        return $query
            ->where('runtime_status', RuntimeStatus::Running)
            ->where('status', '!=', ProjectStatus::Suspended)
            ->whereNotNull('active_deployment_id')
            ->whereDoesntHave('activeDeployment', fn (Builder $deployment) => $deployment
                ->where('serving_mode', ServingMode::Files))
            ->whereDoesntHave('agentCommands', fn (Builder $commands) => $commands
                ->open()
                ->whereIn('type', AgentCommandType::projectLifecycleCases()));
    }
}
