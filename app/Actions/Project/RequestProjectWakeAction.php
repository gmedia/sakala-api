<?php

declare(strict_types=1);

namespace App\Actions\Project;

use App\Enums\ProjectStatus;
use App\Enums\RuntimeStatus;
use App\Exceptions\Runtime\ProjectNotSleepingException;
use App\Exceptions\Runtime\ProjectSuspendedException;
use App\Exceptions\Runtime\ProjectWakeLimitExceededException;
use App\Exceptions\Runtime\StaticFilesNeverSleepException;
use App\Models\AgentCommand;
use App\Models\Project;
use App\Models\User;
use App\Services\Runtime\ContainerSlotLock;
use App\Services\Runtime\PilotRuntimeLimitService;
use App\Services\Runtime\ProjectWorkloadService;
use App\Support\Database\TransactionRetry;
use Illuminate\Support\Facades\DB;

/**
 * Ask the node that keeps a sleeping project's container to start it again.
 * Used by the sleeping page (anonymous) and by the console (a member). A wake
 * that is already queued or running is returned instead of a second one, so
 * the sleeping page may ask on every reload.
 */
final class RequestProjectWakeAction
{
    /** `request_context.reason` of a WakeProject a visitor or member asked for. */
    public const REASON = 'wake';

    public const SOURCE_PUBLIC = 'public';

    public const SOURCE_CONSOLE = 'console';

    /** `actor_id` of a wake requested by a visitor of the sleeping page. */
    public const PUBLIC_ACTOR_ID = 'public-wake';

    public function __construct(
        private readonly PilotRuntimeLimitService $limits,
        private readonly ProjectWorkloadService $workloads,
        private readonly CreateWakeProjectCommandAction $createWakeCommand,
        private readonly ContainerSlotLock $slotLock,
    ) {}

    /**
     * @throws ProjectSuspendedException
     * @throws ProjectNotSleepingException
     * @throws ProjectWakeLimitExceededException
     * @throws StaticFilesNeverSleepException
     *
     * A class seat whose class is full throws ClassroomContainerLimitException
     * when $user is set (the Console); the public wake gets
     * ProjectWakeLimitExceededException. Not listed with @throws, so the
     * public wake's OpenAPI does not show a 422 it never answers. A project
     * whose active deployment the node serves as files never sleeps
     * (StaticFilesNeverSleepException); the public wake catches it and
     * answers 202, like for any project that is not asleep.
     */
    public function handle(Project $project, ?User $user = null): AgentCommand
    {
        return DB::transaction(function () use ($project, $user): AgentCommand {
            // The workspace, then a class seat's class, before the project
            // (ContainerSlotLock): two wakes, or a wake and a deployment, in
            // one workspace or one class are counted one at a time.
            $classroom = $this->slotLock->lock($project->workspace_id);

            /** @var Project $locked */
            $locked = Project::query()->lockForUpdate()->findOrFail($project->id);

            // Polling never offers a WakeProject for a suspended project either.
            if ($locked->status === ProjectStatus::Suspended) {
                throw new ProjectSuspendedException;
            }

            // Checked before the runtime state, so the Console learns why
            // and the node is never sent a WakeProject it would fail.
            if ($this->workloads->activeWorkload($locked)?->servesFiles() === true) {
                throw new StaticFilesNeverSleepException;
            }

            if ($locked->runtime_status !== RuntimeStatus::Sleeping) {
                throw new ProjectNotSleepingException($locked->runtime_status->value);
            }

            $deployment = $this->workloads->activeWorkload($locked);

            if ($deployment === null) {
                throw new ProjectNotSleepingException($locked->runtime_status->value);
            }

            $open = $this->createWakeCommand->open($locked);

            if ($open !== null) {
                return $open;
            }

            $this->limits->checkWakeLimit($locked, $deployment, exposeUsage: $user !== null, classroom: $classroom);

            // A visitor is not identified: no address or user agent is kept.
            return $this->createWakeCommand->handle(
                deployment: $deployment,
                reason: self::REASON,
                source: $user === null ? self::SOURCE_PUBLIC : self::SOURCE_CONSOLE,
                user: $user,
                systemActorId: self::PUBLIC_ACTOR_ID,
            );
        }, TransactionRetry::ATTEMPTS);
    }
}
