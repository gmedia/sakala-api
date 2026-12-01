<?php

declare(strict_types=1);

namespace App\Services\Learn;

use App\Enums\DeploymentBuildMode;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\Workspace;
use App\Services\Runtime\PilotRuntimeLimitService;
use App\Support\Database\RowLock;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the seats of one class use of the node together (ADR-026 §4): their
 * running containers and their builds in the rolling hour, against the
 * class limits of the host profile (ClassroomRules). PilotRuntimeLimitService
 * checks them after the seat's own limits.
 *
 * Lock order of every path that changes what a class runs: users, then
 * workspaces (the host, or the seat being deployed), then classrooms, then
 * limit_profiles, then projects. A deployment, a wake, and an unsuspend lock
 * the workspace, then a seat's class (lockClassroomOfSeat()), then the
 * project (ContainerSlotLock). The class row is taken
 * FOR NO KEY UPDATE: two seats of one class are counted one at a time, and a
 * row that only references the class (an enrollment, an assignment) is not
 * held up by a deployment.
 */
final class ClassroomCapacity
{
    public function __construct(
        private readonly ClassroomRules $rules,
    ) {}

    /**
     * The class $workspace is a seat of, without a lock, with its host and
     * the host's profile; null for any other workspace.
     */
    public function classroomOfSeat(?Workspace $workspace): ?Classroom
    {
        $id = $this->classroomIdOfSeat($workspace);

        return $id === null ? null : Classroom::query()->with('host.limitProfile')->find($id);
    }

    /**
     * Locks the class $workspace is a seat of, for the caller's transaction,
     * and returns it; null (and no lock) for any other workspace. The caller
     * has locked nothing after workspaces yet (see the lock order above).
     */
    public function lockClassroomOfSeat(?Workspace $workspace): ?Classroom
    {
        $id = $this->classroomIdOfSeat($workspace);

        return $id === null ? null : Classroom::query()->with('host.limitProfile')->whereKey($id)->lock(RowLock::NO_KEY_UPDATE)->first();
    }

    /** Running containers all seats of the class may hold together. */
    public function maxActiveContainers(Classroom $classroom): int
    {
        return $this->rules->maxActiveContainersFor($classroom->host);
    }

    /** Builds all seats of the class may start in the rolling hour; null for no class limit. */
    public function maxBuildsPerHour(Classroom $classroom): ?int
    {
        return $this->rules->maxBuildsPerHourFor($classroom->host);
    }

    /**
     * Running containers of every seat of the class, ended enrollments
     * included (a seat runs until the class cycle puts it to sleep): what
     * Project::heldContainers() counts for a workspace, summed. One query.
     */
    public function activeContainersIn(Classroom $classroom, ?Project $except = null): int
    {
        return Project::query()
            ->whereIn('workspace_id', $this->seatIdsOf($classroom))
            ->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except?->id))
            ->holdingContainers()
            ->get()
            ->sum(static fn (Project $project): int => $project->heldContainers());
    }

    /**
     * Deployments of the class's seats, deleted projects included, created
     * in the rolling hour that build an image, like the workspace build
     * limit counts them. Served by `deployments (project_id, created_at)`.
     *
     * @return Builder<Deployment>
     */
    public function buildsInWindow(Classroom $classroom): Builder
    {
        return Deployment::query()
            ->whereIn('project_id', Project::withTrashed()->select('id')->whereIn('workspace_id', $this->seatIdsOf($classroom)))
            ->where('created_at', '>', now()->subSeconds(PilotRuntimeLimitService::BUILD_RATE_WINDOW_SECONDS))
            ->where('build_mode', '!=', DeploymentBuildMode::Reused->value);
    }

    /** @return Builder<ClassroomEnrollment> */
    private function seatIdsOf(Classroom $classroom): Builder
    {
        return ClassroomEnrollment::query()
            ->select('seat_workspace_id')
            ->where('classroom_id', $classroom->id)
            ->whereNotNull('seat_workspace_id');
    }

    private function classroomIdOfSeat(?Workspace $workspace): ?string
    {
        if ($workspace === null || ! $workspace->isClassSeat()) {
            return null;
        }

        /** @var string|null */
        return ClassroomEnrollment::query()->where('seat_workspace_id', $workspace->id)->value('classroom_id');
    }
}
