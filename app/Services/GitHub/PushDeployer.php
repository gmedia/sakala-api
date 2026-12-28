<?php

declare(strict_types=1);

namespace App\Services\GitHub;

use App\Actions\Deployment\CreateDeploymentAction;
use App\Data\Deployment\CreateDeploymentData;
use App\Data\Deployment\WaitingPushClaimData;
use App\Data\GitHub\PushData;
use App\Data\GitHub\PushDeployOutcomeData;
use App\Data\Notification\ProjectAlertMailData;
use App\Enums\BucketStatus;
use App\Enums\DatabaseStatus;
use App\Enums\DeploymentTrigger;
use App\Enums\NotificationCategory;
use App\Enums\ProjectAlert;
use App\Enums\ValkeyStatus;
use App\Enums\WaitingPushReason;
use App\Enums\WorkspaceRole;
use App\Exceptions\Bucket\BucketEndpointUnavailableException;
use App\Exceptions\Bucket\BucketKeyRotatingException;
use App\Exceptions\Bucket\BucketNotReadyException;
use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Exceptions\Classroom\ClassroomBuildLimitException;
use App\Exceptions\Classroom\ClassroomContainerLimitException;
use App\Exceptions\Classroom\ClassroomParticipantRemovedException;
use App\Exceptions\Classroom\ProjectMovedException;
use App\Exceptions\Database\DatabaseEndpointUnavailableException;
use App\Exceptions\Database\DatabaseNotReadyException;
use App\Exceptions\Deployment\WaitingPushChangedException;
use App\Exceptions\Runtime\ActiveContainerLimitExceededException;
use App\Exceptions\Runtime\ActiveDeploymentLimitExceededException;
use App\Exceptions\Runtime\BuildRateLimitExceededException;
use App\Exceptions\Runtime\ProjectReleaseCommandUnsupportedException;
use App\Exceptions\Runtime\ProjectSuspendedException;
use App\Exceptions\Runtime\ProjectWorkerProcessesUnsupportedException;
use App\Exceptions\Runtime\RepositoryAccessRevokedException;
use App\Exceptions\Runtime\WorkerContainerLimitExceededException;
use App\Exceptions\Valkey\ValkeyNodeMismatchException;
use App\Exceptions\Valkey\ValkeyNotReadyException;
use App\Exceptions\Valkey\ValkeyPasswordRotatingException;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkspaceMember;
use App\Services\Notification\UserNotifier;

/**
 * Deploys one project for a verified push, right when it arrives
 * (CreatePushDeploymentsAction) or once a waiting one may start
 * (StartWaitingPushesAction), so both go through the same checks, as the same
 * person, and say the same when a push is not deployed.
 */
final class PushDeployer
{
    /** Audit action of a push that auto-deploy could not deploy (a limit, access, suspension, ...). */
    public const AUTO_DEPLOY_SKIPPED_ACTION = 'project.auto_deploy_skipped';

    /** Audit reason of a push skipped because no node runs the project's release command. */
    private const SKIP_RELEASE_COMMAND_UNSUPPORTED = 'release_command_unsupported';

    /** Audit reason of a push skipped because the attached Valkey store is not ready (ADR-023). */
    public const SKIP_VALKEY_NOT_READY = 'valkey_not_ready';

    /** Audit reason of a push skipped while the attached Valkey store's password rotation is unconfirmed. */
    public const SKIP_VALKEY_PASSWORD_ROTATING = 'valkey_password_rotating';

    /** Audit reason of a push skipped because the project runs on another node than its Valkey store. */
    public const SKIP_VALKEY_NODE_MISMATCH = 'valkey_node_mismatch';

    /** Audit reason of a push skipped by the workspace's worker container limit (ADR-022). */
    private const SKIP_WORKER_CONTAINER_LIMIT = 'worker_container_limit';

    /** Audit reason of a push skipped because no node runs the project's worker processes. */
    private const SKIP_WORKER_PROCESSES_UNSUPPORTED = 'worker_processes_unsupported';

    /** Audit reason of a push to a class seat whose class has ended (ADR-026, slice A5). */
    private const SKIP_CLASSROOM_ARCHIVED = 'classroom_archived';

    /** Audit reason of a push to a class seat whose participant a teacher removed (ADR-026, slice A5). */
    private const SKIP_CLASSROOM_PARTICIPANT_REMOVED = 'classroom_participant_removed';

    /** Audit reason of a push that arrived while the project moved to another workspace (ADR-026, slice A5). */
    public const SKIP_PROJECT_MOVED = 'project_moved';

    /** Audit reason of a push skipped because the attached database's node has not reported its endpoint. */
    public const SKIP_DATABASE_ENDPOINT_UNAVAILABLE = 'database_endpoint_unavailable';

    /** Audit reason of a push skipped because the attached database is still being created, or failed to be. */
    public const SKIP_DATABASE_NOT_READY = 'database_not_ready';

    /** Audit reason of a push skipped because the attached bucket's node has not reported its endpoint. */
    public const SKIP_BUCKET_ENDPOINT_UNAVAILABLE = 'bucket_endpoint_unavailable';

    /** Audit reason of a push skipped because the attached bucket is still being created, or failed to be. */
    public const SKIP_BUCKET_NOT_READY = 'bucket_not_ready';

    /** Audit reason of a push skipped while the attached bucket's key rotation is unconfirmed (BucketKeyWindow). */
    public const SKIP_BUCKET_KEY_ROTATING = 'bucket_key_rotating';

    /** Audit reason of a push skipped because nobody the project's access rests on can read the repository any more. */
    public const SKIP_REPOSITORY_ACCESS_REVOKED = 'repository_access_revoked';

    /** Audit reason of a push skipped because the project is suspended. */
    public const SKIP_PROJECT_SUSPENDED = 'project_suspended';

    /** Audit reason of a push that waited as long as a push may (WaitingPush::MAX_WAIT_HOURS). */
    public const SKIP_WAITING_PUSH_EXPIRED = 'waiting_push_expired';

    /** Audit reason of a waiting push whose commit left the branch: a force push, or the branch is gone. */
    public const SKIP_COMMIT_NOT_ON_BRANCH = 'commit_not_on_branch';

    public const REPOSITORY_ACCESS_REVOKED_MESSAGE = 'Pembuat proyek tidak lagi punya akses ke repository ini di GitHub atau sudah keluar dari workspace, jadi push terbaru tidak di-deploy.';

    public const PROJECT_SUSPENDED_MESSAGE = 'Proyek ini sedang ditangguhkan, jadi push terbaru tidak di-deploy.';

    public function __construct(
        private readonly CreateDeploymentAction $createDeployment,
        private readonly UserNotifier $notifier,
    ) {}

    /**
     * Changes nothing but creating the deployment: the caller keeps the push
     * waiting or reports it as skipped. `$claim` names the waiting push this
     * deployment is for; it is checked under the project lock.
     */
    public function attempt(Project $project, PushData $push, ?WaitingPushClaimData $claim = null): PushDeployOutcomeData
    {
        $actor = $this->actorFor($project);

        if ($actor === null) {
            return PushDeployOutcomeData::skipped($actor, 'no_workspace_owner', 'Tidak ada pemilik atau anggota workspace yang bisa menjalankan deployment, jadi push terbaru tidak di-deploy.');
        }

        if ($actor->requiresLegalAcceptance()) {
            return PushDeployOutcomeData::skipped($actor, 'legal_acceptance_required', 'Syarat Layanan atau Kebijakan Penggunaan Wajar terbaru belum kamu setujui, jadi push terbaru tidak di-deploy. Setujui dulu di Console, lalu deploy manual.');
        }

        try {
            return PushDeployOutcomeData::started($this->createDeployment->handle(
                project: $project,
                user: $actor,
                data: new CreateDeploymentData(
                    branch: $push->branch,
                    idempotencyKey: $push->idempotencyKey(),
                    trigger: DeploymentTrigger::Webhook,
                    commit_sha: $push->commitSha,
                    commit_message: $push->commitMessage,
                    triggeredByName: $push->pusherName,
                    waitingPush: $claim,
                ),
            ));
        } catch (ActiveDeploymentLimitExceededException) {
            return PushDeployOutcomeData::waiting(WaitingPushReason::ActiveDeploymentLimit);
        } catch (ActiveContainerLimitExceededException) {
            return PushDeployOutcomeData::skipped($actor, 'active_container_limit', 'Workspace ini sudah menjalankan proyek sebanyak batasnya, jadi push terbaru tidak di-deploy.');
        } catch (BuildRateLimitExceededException $e) {
            return PushDeployOutcomeData::waiting(WaitingPushReason::BuildRateLimit, $e->retryAfterSeconds);
        } catch (ClassroomContainerLimitException $e) {
            // A class seat's class limits (ADR-026) keep the reasons of the workspace limits.
            return PushDeployOutcomeData::skipped($actor, 'active_container_limit', "Kelas ini sedang menjalankan {$e->inUse} dari {$e->limit} aplikasi, jadi push terbaru tidak di-deploy. Deploy manual beberapa menit lagi.");
        } catch (ClassroomBuildLimitException $e) {
            return PushDeployOutcomeData::waiting(WaitingPushReason::BuildRateLimit, $e->retryAfter);
        } catch (WaitingPushChangedException) {
            return PushDeployOutcomeData::changed();
        } catch (RepositoryAccessRevokedException) {
            return PushDeployOutcomeData::skipped($actor, self::SKIP_REPOSITORY_ACCESS_REVOKED, self::REPOSITORY_ACCESS_REVOKED_MESSAGE);
        } catch (ProjectSuspendedException) {
            return PushDeployOutcomeData::skipped($actor, self::SKIP_PROJECT_SUSPENDED, self::PROJECT_SUSPENDED_MESSAGE);
        } catch (DatabaseEndpointUnavailableException $e) {
            return PushDeployOutcomeData::skipped($actor, self::SKIP_DATABASE_ENDPOINT_UNAVAILABLE, "Server database untuk {$e->database->name} belum melaporkan alamatnya, jadi push terbaru tidak di-deploy. Deploy manual beberapa saat lagi.");
        } catch (DatabaseNotReadyException $e) {
            return PushDeployOutcomeData::skipped($actor, self::SKIP_DATABASE_NOT_READY, $e->status === DatabaseStatus::Provisioning
                ? 'Database proyek ini masih dibuat, jadi push terbaru tidak di-deploy. Deploy manual setelah database-nya siap.'
                : 'Database proyek ini gagal dibuat, jadi push terbaru tidak di-deploy. Lepas database itu dari proyek, buat yang baru, lalu deploy manual.');
        } catch (BucketEndpointUnavailableException $e) {
            return PushDeployOutcomeData::skipped($actor, self::SKIP_BUCKET_ENDPOINT_UNAVAILABLE, "Server penyimpanan untuk bucket {$e->bucket->name} belum melaporkan alamatnya, jadi push terbaru tidak di-deploy. Deploy manual beberapa saat lagi.");
        } catch (BucketKeyRotatingException $e) {
            return PushDeployOutcomeData::skipped($actor, self::SKIP_BUCKET_KEY_ROTATING, "Secret key bucket {$e->bucket->name} sedang diganti dan belum dipastikan, jadi push terbaru tidak di-deploy. Deploy manual setelah penggantiannya selesai.");
        } catch (BucketNotReadyException $e) {
            return PushDeployOutcomeData::skipped($actor, self::SKIP_BUCKET_NOT_READY, $e->status === BucketStatus::Provisioning
                ? 'Bucket proyek ini masih dibuat, jadi push terbaru tidak di-deploy. Deploy manual setelah bucket-nya siap.'
                : 'Bucket proyek ini gagal dibuat, jadi push terbaru tidak di-deploy. Lepas bucket itu dari proyek, buat yang baru, lalu deploy manual.');
        } catch (ValkeyNotReadyException $e) {
            return PushDeployOutcomeData::skipped($actor, self::SKIP_VALKEY_NOT_READY, match ($e->status) {
                ValkeyStatus::Provisioning => 'Valkey proyek ini masih dibuat, jadi push terbaru tidak di-deploy. Deploy manual setelah Valkey-nya siap.',
                ValkeyStatus::Failed => 'Valkey proyek ini gagal dibuat, jadi push terbaru tidak di-deploy. Lepas Valkey itu dari proyek, buat yang baru, lalu deploy manual.',
                default => 'Valkey proyek ini sedang dihapus, jadi push terbaru tidak di-deploy. Lepas Valkey itu dari proyek, lalu deploy manual.',
            });
        } catch (ValkeyPasswordRotatingException $e) {
            return PushDeployOutcomeData::skipped($actor, self::SKIP_VALKEY_PASSWORD_ROTATING, "Password Valkey {$e->valkey->name} sedang diganti dan belum dipastikan, jadi push terbaru tidak di-deploy. Deploy manual setelah penggantiannya selesai.");
        } catch (ValkeyNodeMismatchException $e) {
            return PushDeployOutcomeData::skipped($actor, self::SKIP_VALKEY_NODE_MISMATCH, "Proyek ini berjalan di server lain dari Valkey {$e->valkey->name}, jadi push terbaru tidak di-deploy. Lepas Valkey itu dari proyek, lalu deploy manual.");
        } catch (ProjectReleaseCommandUnsupportedException) {
            return PushDeployOutcomeData::skipped($actor, self::SKIP_RELEASE_COMMAND_UNSUPPORTED, 'Node yang menjalankan proyek ini belum mendukung perintah rilis, jadi push terbaru tidak di-deploy. Kosongkan perintah rilis di pengaturan proyek, atau tunggu operator memperbarui agent, lalu deploy manual.');
        } catch (WorkerContainerLimitExceededException $e) {
            return PushDeployOutcomeData::skipped($actor, self::SKIP_WORKER_CONTAINER_LIMIT, "Workspace ini sudah menjalankan worker sebanyak batasnya ({$e->limit}), jadi push terbaru tidak di-deploy. Kurangi replika worker atau tunggu proyek lain yang punya worker tidur, lalu deploy manual.");
        } catch (ProjectWorkerProcessesUnsupportedException) {
            return PushDeployOutcomeData::skipped($actor, self::SKIP_WORKER_PROCESSES_UNSUPPORTED, 'Node yang menjalankan proyek ini belum mendukung worker, jadi push terbaru tidak di-deploy. Hapus worker di pengaturan proyek, atau tunggu operator memperbarui agent, lalu deploy manual.');
        } catch (ClassroomArchivedException) {
            return PushDeployOutcomeData::skipped($actor, self::SKIP_CLASSROOM_ARCHIVED, 'Kelas untuk ruang peserta ini sudah selesai, jadi push terbaru tidak di-deploy. Pindahkan proyek ke workspace pribadimu kalau ingin terus men-deploy-nya.');
        } catch (ClassroomParticipantRemovedException) {
            return PushDeployOutcomeData::skipped($actor, self::SKIP_CLASSROOM_PARTICIPANT_REMOVED, 'Kamu sudah dikeluarkan dari kelas ini, jadi push terbaru tidak di-deploy. Pindahkan proyek ke workspace pribadimu kalau ingin terus men-deploy-nya.');
        } catch (ProjectMovedException) {
            return PushDeployOutcomeData::skipped($actor, self::SKIP_PROJECT_MOVED, 'Proyek ini sedang dipindahkan ke workspace lain saat push tiba, jadi push terbaru tidak di-deploy. Deploy manual sekarang.');
        }
    }

    /**
     * Audits a push that is not deployed and tells the workspace's owners and
     * members, by email too. `$actor` is who the push would have deployed as;
     * they hear about it by email with the workspace owners.
     */
    public function reportSkip(Project $project, ?User $actor, string $reason, string $commit, string $message): void
    {
        AuditEvent::create([
            'actor_type' => 'github_app',
            'action' => self::AUTO_DEPLOY_SKIPPED_ACTION,
            'subject_type' => Project::class,
            'subject_id' => $project->id,
            'metadata' => ['reason' => $reason, 'commit_sha' => $commit],
        ]);

        $this->notifier->sendToProject(
            $project,
            NotificationCategory::ProjectIssue,
            'Auto-deploy dilewati',
            "{$project->name}: {$message}",
        );

        $this->notifier->emailProject($project, new ProjectAlertMailData(
            alert: ProjectAlert::AutoDeploySkipped,
            projectId: $project->id,
            projectName: $project->name,
            summary: $message,
            previousVersionServing: $project->active_deployment_id !== null,
        ), $actor);
    }

    /**
     * Who a push deploys as. In a personal workspace that is the owner, as
     * before workspaces. On a team it is the creator while they can still
     * deploy there, and otherwise the longest-standing owner, so a creator who
     * left does not stop auto-deploy. Their legal acceptance is what counts.
     * By role alone: whoever pushes proved themselves to GitHub, so a creator or
     * owner the team shut out for want of two-factor authentication does not
     * stop its production.
     */
    public function actorFor(Project $project): ?User
    {
        $workspace = $project->workspace;

        if ($workspace === null) {
            return null;
        }

        if ($workspace->isPersonal()) {
            return $workspace->personalUser;
        }

        $creatorRole = $project->user === null ? null : $workspace->roleOf($project->user);

        if ($creatorRole?->managesProjects() === true) {
            return $project->user;
        }

        $ownerId = WorkspaceMember::query()
            ->where('workspace_id', $workspace->id)
            ->where('role', WorkspaceRole::Owner->value)
            ->orderBy('created_at')
            ->orderBy('id')
            ->value('user_id');

        return $ownerId === null ? null : User::query()->whereKey($ownerId)->first();
    }
}
