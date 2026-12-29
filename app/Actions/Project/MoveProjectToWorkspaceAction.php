<?php

declare(strict_types=1);

namespace App\Actions\Project;

use App\Actions\Workspace\CreatePersonalWorkspaceAction;
use App\Data\Learn\ProjectMoveShortfallData;
use App\Data\Runtime\WorkspaceLimitsData;
use App\Enums\CustomDomainStatus;
use App\Enums\DatabaseExportDeletionReason;
use App\Enums\DatabaseStatus;
use App\Enums\ManagedResourceType;
use App\Enums\ProjectMoveResource;
use App\Enums\WorkspaceRole;
use App\Exceptions\Classroom\ProjectMoveBlockedException;
use App\Exceptions\Classroom\ProjectMovedException;
use App\Exceptions\Classroom\ProjectMoveQuotaExceededException;
use App\Models\AssignmentSubmission;
use App\Models\AuditEvent;
use App\Models\BucketAttachment;
use App\Models\DatabaseAttachment;
use App\Models\Deployment;
use App\Models\ManagedBucket;
use App\Models\ManagedDatabase;
use App\Models\ManagedValkey;
use App\Models\Project;
use App\Models\ProjectDomain;
use App\Models\ProjectSchedule;
use App\Models\User;
use App\Models\ValkeyAttachment;
use App\Models\Workspace;
use App\Services\Database\DatabaseExportBlock;
use App\Services\Database\DatabaseExportDiscarder;
use App\Services\Runtime\PilotRuntimeLimitService;
use App\Support\Formatting\ByteSize;
use App\Support\Learn\ClassroomAudit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * A participant moves a project out of their class seat into their own
 * personal workspace (ADR-026, design section 8), before the seat is
 * deleted or just to keep it. Only the seat's `owner` (the participant), and
 * only into the caller's personal workspace: there is no target to choose.
 * No admin bypass.
 *
 * The project keeps its ID, slug, URL, deployments, variables, schedules,
 * and custom domains; only `workspace_id` changes. The database, bucket, and
 * Valkey store attached to it move along, so a project never leaves its data
 * behind in a seat that will be deleted. That is a change in the control
 * plane only: the node knows a database by `pg_database` and `pg_role`, a
 * bucket by its bucket name and access key, and a Valkey store by its ID,
 * none of which depends on the workspace (sakala-agent payloads, docs/LEARN.md).
 * The running container keeps the limits it started with; the next
 * deployment gets the personal workspace's.
 *
 * Everything moves or nothing does. Refused when the personal workspace does
 * not have room for the project, its running containers and workers, its
 * enabled schedules, its custom domains, and the attached resources
 * (PROJECT_MOVE_QUOTA_EXCEEDED, every limit that does not fit), while a
 * deployment is queued or running, when an attached resource is shared with
 * another project of the seat, or when its name is taken in the personal
 * workspace (PROJECT_MOVE_BLOCKED).
 *
 * The project's links to assignments are released (`project_id` null,
 * `project_moved_at` set): staff see "dipindahkan peserta"; what was
 * submitted before stays until the class is purged.
 *
 * An export of that database is deleted, and exports closed by a suspension
 * in the seat stay closed in the personal workspace (DatabaseExportBlock).
 *
 * Locks, in the order every path keeps: the database's open export command,
 * both workspaces (ID order), then the
 * attached database, bucket, and Valkey store (attaching locks the resource
 * before the project), then the project. A deployment holds the workspace it
 * read before locking the project, and refuses with PROJECT_MOVED when the
 * project moved meanwhile.
 *
 * No class row is locked here, and none may be while the seat is held
 * FOR UPDATE: adding class staff holds the class and then takes
 * FOR KEY SHARE on every seat, so waiting for the class here would deadlock
 * with it. A move that needs the class (to count a class limit, say) locks
 * the seat FOR NO KEY UPDATE first, as ContainerSlotLock does, or reads the
 * class without a lock.
 */
final class MoveProjectToWorkspaceAction
{
    /** Audit action of a move. Usage metering reads its `from_workspace_id` to attribute earlier days. */
    public const AUDIT_ACTION = 'project.moved';

    /** Tries when an attachment changes between reading and locking it. */
    private const ATTEMPTS = 3;

    public function __construct(
        private readonly CreatePersonalWorkspaceAction $personalWorkspaces,
        private readonly PilotRuntimeLimitService $limits,
        private readonly DatabaseExportDiscarder $databaseExports,
        private readonly DatabaseExportBlock $databaseExportBlock,
    ) {}

    /**
     * @throws AuthorizationException when the caller does not own the project's class seat
     * @throws ProjectMoveQuotaExceededException
     * @throws ProjectMoveBlockedException
     * @throws ProjectMovedException when the project moved or its attachments kept changing meanwhile
     */
    public function handle(User $actor, Project $project): Project
    {
        $sourceId = $project->workspace_id;
        $personalId = $this->personalWorkspaces->handle($actor)->id;

        if ($sourceId === null || $sourceId === $personalId) {
            throw new AuthorizationException;
        }

        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            $moved = $this->attempt($actor, $project->id, $sourceId, $personalId);

            if ($moved !== null) {
                return $moved;
            }
        }

        throw new ProjectMovedException;
    }

    /** @return Project|null Null when an attachment changed before the project was locked: try again. */
    private function attempt(User $actor, string $projectId, string $sourceId, string $personalId): ?Project
    {
        $attached = $this->attachedIds($projectId);

        return DB::transaction(function () use ($actor, $projectId, $sourceId, $personalId, $attached): ?Project {
            // A report on an export locks its command before the database.
            if ($attached['database'] !== null) {
                $this->databaseExports->lockCommands($attached['database']);
            }

            $workspaces = Workspace::query()->whereKey([$sourceId, $personalId])->orderBy('id')->lockForUpdate()->with('limitProfile')->get()->keyBy('id');
            /** @var Workspace|null $seat */
            $seat = $workspaces->get($sourceId);
            /** @var Workspace $personal */
            $personal = $workspaces->get($personalId);

            // Checked again under the lock: the request may be stale.
            if ($seat === null || ! $seat->isClassSeat() || $seat->roleOf($actor) !== WorkspaceRole::Owner) {
                throw new AuthorizationException;
            }

            $database = $attached['database'] === null ? null : ManagedDatabase::query()->whereKey($attached['database'])->lockForUpdate()->first();
            $bucket = $attached['bucket'] === null ? null : ManagedBucket::query()->whereKey($attached['bucket'])->lockForUpdate()->first();
            $valkey = $attached['valkey'] === null ? null : ManagedValkey::query()->whereKey($attached['valkey'])->lockForUpdate()->first();

            /** @var Project $locked */
            $locked = Project::query()->whereKey($projectId)->lockForUpdate()->firstOrFail();

            if ($locked->workspace_id !== $sourceId) {
                throw new ProjectMovedException;
            }

            if ($this->attachedIds($projectId) !== $attached) {
                return null;
            }

            if (Deployment::query()->where('project_id', $locked->id)->active()->exists()) {
                throw ProjectMoveBlockedException::deploymentInProgress();
            }

            $this->ensureMovable($locked, $personal, $database, $bucket, $valkey);
            $this->ensureFits($locked, $personal, $database, $bucket, $valkey);

            // An export belongs to the workspace that asked for it.
            if ($database !== null) {
                $this->databaseExports->discardAllOf($actor, $database, DatabaseExportDeletionReason::DatabaseMoved);
            }

            $this->databaseExportBlock->follow($seat, $personal);

            $locked->update(['workspace_id' => $personal->id]);
            $this->moveResource($database, ManagedResourceType::Database, $personal);
            $this->moveResource($bucket, ManagedResourceType::Bucket, $personal);
            $this->moveResource($valkey, ManagedResourceType::Valkey, $personal);

            $released = $this->releaseSubmissions($locked, $actor);

            AuditEvent::query()->create([
                'actor_type' => User::class,
                'actor_id' => (string) $actor->id,
                'action' => self::AUDIT_ACTION,
                'subject_type' => Project::class,
                'subject_id' => $locked->id,
                'metadata' => [
                    'from_workspace_id' => $seat->id,
                    'to_workspace_id' => $personal->id,
                    'database_id' => $database?->id,
                    'bucket_id' => $bucket?->id,
                    'valkey_id' => $valkey?->id,
                    'released_submissions' => $released,
                ],
            ]);

            return $locked->refresh();
        });
    }

    /**
     * The attached resource IDs, read without a lock.
     *
     * @return array{database: string|null, bucket: string|null, valkey: string|null}
     */
    private function attachedIds(string $projectId): array
    {
        /** @var string|null $database */
        $database = DatabaseAttachment::query()->where('project_id', $projectId)->value('database_id');
        /** @var string|null $bucket */
        $bucket = BucketAttachment::query()->where('project_id', $projectId)->value('bucket_id');
        /** @var string|null $valkey */
        $valkey = ValkeyAttachment::query()->where('project_id', $projectId)->value('valkey_id');

        return ['database' => $database, 'bucket' => $bucket, 'valkey' => $valkey];
    }

    /** Another project of the seat using the resource, or its name taken in the personal workspace. */
    private function ensureMovable(Project $project, Workspace $personal, ?ManagedDatabase $database, ?ManagedBucket $bucket, ?ManagedValkey $valkey): void
    {
        $resources = [
            [ManagedResourceType::Database, $database, DatabaseAttachment::class, 'database_id', ManagedDatabase::class],
            [ManagedResourceType::Bucket, $bucket, BucketAttachment::class, 'bucket_id', ManagedBucket::class],
            [ManagedResourceType::Valkey, $valkey, ValkeyAttachment::class, 'valkey_id', ManagedValkey::class],
        ];

        foreach ($resources as [$type, $resource, $attachment, $key, $class]) {
            if ($resource === null) {
                continue;
            }

            if ($attachment::query()->where($key, $resource->id)->where('project_id', '!=', $project->id)->exists()) {
                throw ProjectMoveBlockedException::resourceShared($type, $resource->name);
            }

            if ($class::query()->where('workspace_id', $personal->id)->where('name', $resource->name)->exists()) {
                throw ProjectMoveBlockedException::nameTaken($type, $resource->name);
            }
        }
    }

    /** @throws ProjectMoveQuotaExceededException listing every limit that does not fit */
    private function ensureFits(Project $project, Workspace $personal, ?ManagedDatabase $database, ?ManagedBucket $bucket, ?ManagedValkey $valkey): void
    {
        $limits = $this->limits->limitsFor($personal);
        $holding = Project::query()->whereKey($project->id)->holdingContainers()->first();
        $personalHolding = Project::query()->where('workspace_id', $personal->id)->holdingContainers()->get();
        $databaseCounts = $database !== null && in_array($database->status, DatabaseStatus::countedCases(), true);

        $needs = [
            [ProjectMoveResource::Projects, $limits->max_projects, Project::query()->where('workspace_id', $personal->id)->count(), 1],
            [ProjectMoveResource::ActiveContainers, $limits->max_active_containers, (int) $personalHolding->sum(static fn (Project $other): int => $other->heldContainers()), $holding?->heldContainers() ?? 0],
            [ProjectMoveResource::WorkerContainers, $limits->max_worker_containers, (int) $personalHolding->sum(static fn (Project $other): int => $other->heldWorkerContainers()), $holding?->heldWorkerContainers() ?? 0],
            [ProjectMoveResource::Schedules, $limits->max_schedules, ProjectSchedule::enabledCountIn($personal->id), $project->schedules()->where('enabled', true)->count()],
            [ProjectMoveResource::CustomDomains, $limits->max_custom_domains, ProjectDomain::countIn($personal->id), $project->domains()->whereIn('status', CustomDomainStatus::countedCases())->count()],
            [ProjectMoveResource::Databases, $limits->max_databases, ManagedDatabase::countIn($personal->id), $databaseCounts ? 1 : 0],
            [ProjectMoveResource::Buckets, $limits->max_buckets, ManagedBucket::countIn($personal->id), $bucket === null ? 0 : 1],
            [ProjectMoveResource::BucketStorageMb, $limits->max_bucket_storage_mb, ManagedBucket::reservedMbIn($personal->id), $bucket->reserved_quota_mb ?? 0],
            [ProjectMoveResource::Valkeys, $limits->max_valkeys, ManagedValkey::countIn($personal->id), $valkey === null ? 0 : 1],
            [ProjectMoveResource::ValkeyMemoryMb, $limits->max_valkey_memory_mb, ManagedValkey::reservedMbIn($personal->id), $valkey->reserved_maxmemory_mb ?? 0],
        ];

        $shortfalls = [];

        foreach ($needs as [$resource, $limit, $inUse, $needed]) {
            if ($needed > 0 && $inUse + $needed > $limit) {
                $shortfalls[] = new ProjectMoveShortfallData($resource, $limit, $inUse, $needed);
            }
        }

        $storage = $this->databaseStorageShortfall($limits, $personal, $database);

        if ($storage !== null) {
            $shortfalls[] = $storage;
        }

        if ($shortfalls !== []) {
            throw new ProjectMoveQuotaExceededException($shortfalls);
        }
    }

    /**
     * Database storage is compared in bytes, as the storage quota sweep
     * compares it, and reported in whole MB rounded up.
     */
    private function databaseStorageShortfall(WorkspaceLimitsData $limits, Workspace $personal, ?ManagedDatabase $database): ?ProjectMoveShortfallData
    {
        $needed = (int) ($database->size_bytes ?? 0);

        if ($needed === 0) {
            return null;
        }

        $inUse = ManagedDatabase::storageBytesIn($personal->id);

        if ($inUse + $needed <= $limits->max_database_storage_mb * ByteSize::BYTES_PER_MEGABYTE) {
            return null;
        }

        return new ProjectMoveShortfallData(
            ProjectMoveResource::DatabaseStorageMb,
            $limits->max_database_storage_mb,
            (int) ceil($inUse / ByteSize::BYTES_PER_MEGABYTE),
            (int) ceil($needed / ByteSize::BYTES_PER_MEGABYTE),
        );
    }

    /** The partial unique index on live names is the last line against a rename that raced the check. */
    private function moveResource(ManagedDatabase|ManagedBucket|ManagedValkey|null $resource, ManagedResourceType $type, Workspace $personal): void
    {
        if ($resource === null) {
            return;
        }

        try {
            DB::transaction(fn () => $resource->forceFill(['workspace_id' => $personal->id])->save());
        } catch (UniqueConstraintViolationException) {
            throw ProjectMoveBlockedException::nameTaken($type, $resource->name);
        }
    }

    /**
     * The project's assignment links are released, so the class no longer
     * follows a project that is not in its seat: staff see `moved`.
     */
    private function releaseSubmissions(Project $project, User $actor): int
    {
        $submissions = AssignmentSubmission::query()->where('project_id', $project->id)->with('assignment.classroom')->get();

        foreach ($submissions as $submission) {
            $submission->update(['project_id' => null, 'project_moved_at' => now()]);
            $classroom = $submission->assignment?->classroom;

            if ($classroom !== null) {
                ClassroomAudit::record($actor, 'classroom.project_moved', $classroom, [
                    'enrollment_id' => $submission->enrollment_id,
                    'assignment_id' => $submission->assignment_id,
                    'project_id' => $project->id,
                ]);
            }
        }

        return $submissions->count();
    }
}
