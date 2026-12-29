<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Auth;

use App\Data\Auth\AccountExportData;
use App\Enums\ApiTokenScope;
use App\Http\Resources\Api\V1\Notification\NotificationResource;
use App\Models\AbuseReport;
use App\Models\AssignmentCheck;
use App\Models\AssignmentSubmission;
use App\Models\ClassroomEnrollment;
use App\Models\ClassroomStaff;
use App\Models\Deployment;
use App\Models\EnvironmentVariable;
use App\Models\Feedback;
use App\Models\GithubInstallation;
use App\Models\InstitutionVerification;
use App\Models\LegalAcceptance;
use App\Models\ManagedDatabase;
use App\Models\OAuthAccount;
use App\Models\PersonalAccessToken;
use App\Models\Project;
use App\Models\ProjectUsageDay;
use App\Models\Workspace;
use App\Models\WorkspaceUsageDay;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Notifications\DatabaseNotification;

/**
 * Every field is named here on purpose. Serializing a model would carry along
 * whatever gets added to it later, and these models sit next to OAuth tokens and
 * secret values.
 *
 * @property AccountExportData $resource
 */
final class AccountExportResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $data = $this->resource;
        $user = $data->user;

        return [
            'exported_at' => $data->exportedAt->toAtomString(),
            'max_items_per_collection' => $data->maxItems,
            /** @var list<string> */
            'truncated' => $data->truncated,
            'account' => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
                'pending_email' => $user->pending_email,
                'email_verified_at' => $user->email_verified_at?->toAtomString(),
                'avatar_url' => $user->avatar_url,
                'role' => $user->role->value,
                'onboarding_source' => $user->onboarding_source?->value,
                'onboarding_role' => $user->onboarding_role?->value,
                'onboarding_completed_at' => $user->onboarding_completed_at?->toAtomString(),
                'notification_preferences' => $user->notificationPreferences()->preferences,
                'notification_email_preferences' => $user->notificationPreferences()->email,
                'last_login_at' => $user->last_login_at?->toAtomString(),
                'created_at' => $user->created_at?->toAtomString(),
                /** Only for an account with two-factor authentication: since when. The secret and codes are never exported. */
                'two_factor_enabled_at' => $this->when(
                    $user->twoFactor?->confirmed_at !== null,
                    static fn (): ?string => $user->twoFactor?->confirmed_at?->toAtomString(),
                ),
                'legal_acceptances' => $user->legalAcceptances->map(static fn (LegalAcceptance $acceptance): array => [
                    'document' => $acceptance->document->value,
                    'version' => $acceptance->version,
                    'action' => $acceptance->action->value,
                    'source' => $acceptance->source->value,
                    'occurred_at' => $acceptance->occurred_at->toAtomString(),
                ])->all(),
                'oauth_accounts' => $user->oauthAccounts->map(static fn (OAuthAccount $account): array => [
                    'provider' => $account->provider->value,
                    'provider_username' => $account->provider_username,
                    'avatar_url' => $account->avatar_url,
                ])->all(),
                'github_installations' => $user->githubInstallations->map(static fn (GithubInstallation $installation): array => [
                    'account_login' => $installation->account_login,
                    'account_type' => $installation->account_type,
                    'repository_selection' => $installation->repository_selection,
                    'status' => $installation->status->value,
                ])->all(),
                /** Campus email verification claims (ADR-025); an address is cleared when its claim ends. */
                'institution_verifications' => $user->institutionVerifications->sortBy('created_at')->values()->map(static fn (InstitutionVerification $claim): array => [
                    'status' => $claim->status->value,
                    'email' => $claim->email,
                    'institution_domain' => $claim->institution_domain,
                    'verified_at' => $claim->verified_at?->toAtomString(),
                    'verified_until' => $claim->verified_until?->toAtomString(),
                    'grace_ends_at' => $claim->grace_ends_at?->toAtomString(),
                    'ended_at' => $claim->ended_at?->toAtomString(),
                    'created_at' => $claim->created_at?->toAtomString(),
                ])->all(),
                /** When the one-time campus invitation email was sent (ADR-025); null when it was not. */
                'campus_invitation_sent_at' => $user->campusInvitation?->sent_at?->toAtomString(),
                /** When this account's objection to that email was recorded; null without one. */
                'campus_invitation_opted_out_at' => $user->campusInvitation?->opted_out_at?->toAtomString(),
                /**
                 * Places in classes (ADR-026): the class, the status, the student number given when joining (this
                 * account's own; never another participant's), when, and this account's submissions with their
                 * checks. An enrollment that ended with a deleted account is no longer linked to it.
                 *
                 * @var list<array{classroom_id: string, classroom_name: string|null, status: string, student_number: string|null, joined_at: string|null, submissions: list<array{assignment_id: string, assignment_title: string|null, due_at: string|null, project_id: string|null, submitted_at: string|null, submitted_deployment_id: string|null, submitted_commit_sha: string|null, late: bool|null, checks: list<array{deployment_id: string|null, trigger: string, result: string, http_status: int|null, duration_ms: int, checked_at: string}>}>}>
                 */
                'classroom_enrollments' => $user->classroomEnrollments->sortBy('created_at')->values()->map(static fn (ClassroomEnrollment $enrollment): array => [
                    'classroom_id' => $enrollment->classroom_id,
                    'classroom_name' => $enrollment->classroom?->name,
                    'status' => $enrollment->status->value,
                    'student_number' => $enrollment->student_number,
                    'joined_at' => $enrollment->joined_at?->toAtomString(),
                    'submissions' => $enrollment->submissions->map(static fn (AssignmentSubmission $submission): array => [
                        'assignment_id' => $submission->assignment_id,
                        'assignment_title' => $submission->assignment?->title,
                        'due_at' => $submission->assignment?->due_at->toAtomString(),
                        'project_id' => $submission->project_id,
                        'submitted_at' => $submission->submitted_at?->toAtomString(),
                        'submitted_deployment_id' => $submission->submitted_deployment_id,
                        'submitted_commit_sha' => $submission->submitted_commit_sha,
                        'late' => $submission->late,
                        'checks' => $submission->checks->map(static fn (AssignmentCheck $check): array => [
                            'deployment_id' => $check->deployment_id,
                            'trigger' => $check->trigger->value,
                            'result' => $check->result->value,
                            'http_status' => $check->http_status,
                            'duration_ms' => $check->duration_ms,
                            'checked_at' => $check->checked_at->toAtomString(),
                        ])->all(),
                    ])->all(),
                ])->all(),
                /**
                 * Classes this account teaches or mentors (ADR-026), without their participants: the class, its
                 * host team, the role, and since when.
                 *
                 * @var list<array{classroom_id: string, classroom_name: string|null, host_workspace_id: string|null, classroom_status: string|null, ends_at: string|null, role: string, added_at: string|null}>
                 */
                'classroom_staff' => $user->classroomStaff->sortBy('created_at')->values()->map(static fn (ClassroomStaff $staff): array => [
                    'classroom_id' => $staff->classroom_id,
                    'classroom_name' => $staff->classroom?->name,
                    'host_workspace_id' => $staff->classroom?->host_workspace_id,
                    'classroom_status' => $staff->classroom?->status->value,
                    'ends_at' => $staff->classroom?->ends_at->toAtomString(),
                    'role' => $staff->role->value,
                    'added_at' => $staff->created_at?->toAtomString(),
                ])->all(),
                'workspaces' => $user->workspaces->map(static fn (Workspace $workspace): array => [
                    'id' => $workspace->id,
                    'name' => $workspace->name,
                    'slug' => $workspace->slug,
                    'type' => $workspace->type->value,
                    'role' => $workspace->membership?->role->value,
                    'joined_at' => $workspace->membership?->created_at?->toAtomString(),
                ])->all(),
            ],
            'projects' => $data->projects->map(static fn (Project $project): array => [
                'id' => $project->id,
                'name' => $project->name,
                'slug' => $project->slug,
                'repository_url' => $project->repository_url,
                'repository_full_name' => $project->repository_full_name,
                'branch' => $project->branch,
                'default_domain' => $project->default_domain,
                'status' => $project->status->value,
                'runtime_status' => $project->runtime_status->value,
                'build_command' => $project->build_command,
                'start_command' => $project->start_command,
                'release_command' => $project->release_command,
                'root_directory' => $project->root_directory,
                'configured_port' => $project->configured_port,
                'auto_deploy' => $project->auto_deploy,
                'thumbnail_url' => $project->thumbnail_url,
                'created_at' => $project->created_at?->toAtomString(),
                'deleted_at' => $project->deleted_at?->toAtomString(),
            ])->all(),
            // The contents are not here: an owner downloads them on the database's page.
            'databases' => $data->databases->map(static fn (ManagedDatabase $database): array => [
                'id' => $database->id,
                'name' => $database->name,
                'engine' => $database->engine->value,
                'status' => $database->status->value,
                'size_bytes' => $database->size_bytes,
                'size_checked_at' => $database->size_checked_at?->toAtomString(),
                'created_at' => $database->created_at?->toAtomString(),
            ])->all(),
            'deployments' => $data->deployments->map(static fn (Deployment $deployment): array => [
                'id' => $deployment->id,
                'project_id' => $deployment->project_id,
                'sequence' => $deployment->sequence,
                'status' => $deployment->status->value,
                'trigger' => $deployment->trigger->value,
                'branch' => $deployment->branch,
                'commit_sha' => $deployment->commit_sha,
                'commit_message' => $deployment->commit_message,
                'failure_code' => $deployment->failure_code,
                'failure_summary' => $deployment->failure_summary,
                'started_at' => $deployment->started_at?->toAtomString(),
                'finished_at' => $deployment->finished_at?->toAtomString(),
                'created_at' => $deployment->created_at?->toAtomString(),
            ])->all(),
            // Names and flags only: a value is never part of an export, secret or not.
            'environment_variables' => $data->environmentVariables->map(static fn (EnvironmentVariable $variable): array => [
                'project_id' => $variable->project_id,
                'name' => $variable->key,
                'is_secret' => $variable->is_secret,
            ])->all(),
            'notifications' => $data->notifications->map(static fn (DatabaseNotification $notification): array => [
                'id' => $notification->id,
                'category' => NotificationResource::payloadString($notification, 'category'),
                'title' => NotificationResource::payloadString($notification, 'title'),
                'message' => NotificationResource::payloadString($notification, 'message'),
                'project_id' => NotificationResource::payloadString($notification, 'project_id'),
                'deployment_id' => NotificationResource::payloadString($notification, 'deployment_id'),
                'read_at' => $notification->read_at?->toAtomString(),
                'created_at' => $notification->created_at?->toAtomString(),
            ])->all(),
            /**
             * Personal access tokens of the account (api #130), newest first: what they are and where they were last
             * used from. Never the token or its hash.
             *
             * @var list<array{id: int, name: string, workspace_id: string|null, workspace_name: string|null, scopes: list<string>, created_at: string|null, expires_at: string|null, last_used_at: string|null, last_used_ip: string|null, last_used_user_agent: string|null}>
             */
            'api_tokens' => $data->apiTokens->map(static fn (PersonalAccessToken $token): array => [
                'id' => $token->id,
                'name' => $token->name,
                'workspace_id' => $token->workspace_id,
                'workspace_name' => $token->workspace?->name,
                'scopes' => ApiTokenScope::toAbilities($token->scopes()),
                'created_at' => $token->created_at?->toAtomString(),
                'expires_at' => $token->expires_at?->toAtomString(),
                'last_used_at' => $token->last_used_at?->toAtomString(),
                'last_used_ip' => $token->last_used_ip,
                'last_used_user_agent' => $token->last_used_user_agent,
            ])->values()->all(),
            /**
             * Metered usage per WIB day (`day`), newest first: of the personal workspace, of every team the account is
             * in, and of its own class seats, never of a seat it only teaches. Bytes are totals of 24 hourly samples
             * (`*_byte_hours`) or the largest one. A ratio is the share of the day that was seen; below 0.95 the
             * figures are a lower bound, and a null one means that no container ran or should have run. A size of 0 may
             * be one nobody knew while `storage_coverage_ratio` is below 1.
             *
             * @var list<array{workspace_id: string, day: string, web_container_minutes: int, worker_container_minutes: int, job_seconds: int, build_seconds: int, memory_mb_minutes: int, cpu_core_minutes: float, coverage_ratio: float|null, database_bytes_max: int, database_byte_hours: int, bucket_bytes_max: int, bucket_byte_hours: int, valkey_used_bytes_max: int, valkey_reserved_byte_hours: int, storage_coverage_ratio: float, computed_at: string}>
             */
            'workspace_usage_days' => $data->workspaceUsageDays->map(static fn (WorkspaceUsageDay $day): array => [
                'workspace_id' => $day->workspace_id,
                'day' => $day->day,
                'web_container_minutes' => $day->web_container_minutes,
                'worker_container_minutes' => $day->worker_container_minutes,
                'job_seconds' => $day->job_seconds,
                'build_seconds' => $day->build_seconds,
                'memory_mb_minutes' => $day->memory_mb_minutes,
                'cpu_core_minutes' => $day->cpu_core_minutes,
                'coverage_ratio' => $day->coverage_ratio,
                'database_bytes_max' => $day->database_bytes_max,
                'database_byte_hours' => $day->database_byte_hours,
                'bucket_bytes_max' => $day->bucket_bytes_max,
                'bucket_byte_hours' => $day->bucket_byte_hours,
                'valkey_used_bytes_max' => $day->valkey_used_bytes_max,
                'valkey_reserved_byte_hours' => $day->valkey_reserved_byte_hours,
                'storage_coverage_ratio' => $day->storage_coverage_ratio,
                'computed_at' => $day->computed_at->toAtomString(),
            ])->values()->all(),
            /**
             * The same per project, of the personal workspace and the account's own class seats. A purged project is
             * only its ID.
             *
             * @var list<array{project_id: string, workspace_id: string, day: string, web_container_minutes: int, worker_container_minutes: int, job_seconds: int, build_seconds: int, memory_mb_minutes: int, cpu_core_minutes: float, coverage_ratio: float|null, computed_at: string}>
             */
            'project_usage_days' => $data->projectUsageDays->map(static fn (ProjectUsageDay $day): array => [
                'project_id' => $day->project_id,
                'workspace_id' => $day->workspace_id,
                'day' => $day->day,
                'web_container_minutes' => $day->web_container_minutes,
                'worker_container_minutes' => $day->worker_container_minutes,
                'job_seconds' => $day->job_seconds,
                'build_seconds' => $day->build_seconds,
                'memory_mb_minutes' => $day->memory_mb_minutes,
                'cpu_core_minutes' => $day->cpu_core_minutes,
                'coverage_ratio' => $day->coverage_ratio,
                'computed_at' => $day->computed_at->toAtomString(),
            ])->values()->all(),
            /** Appeals this account sent against a suspension, newest first. `decision` is null while no admin has decided. */
            'suspension_appeals' => $data->suspensionAppeals->map(static fn (AbuseReport $appeal): array => [
                'reference' => $appeal->reference,
                'project_id' => $appeal->project_id,
                'message' => $appeal->description,
                'decision' => $appeal->appeal_decision?->value,
                'decision_message' => $appeal->resolution,
                'decided_at' => $appeal->resolved_at?->toAtomString(),
                'created_at' => $appeal->created_at?->toAtomString(),
            ])->values()->all(),
            'feedback' => $data->feedback->map(static fn (Feedback $feedback): array => [
                'id' => $feedback->id,
                'category' => $feedback->category->value,
                'message' => $feedback->message,
                'project_id' => $feedback->project_id,
                'deployment_id' => $feedback->deployment_id,
                'consent' => $feedback->consent,
                /** The class of a `learn_pilot` survey answer; null for other categories, and once the class is deleted. */
                'classroom_id' => $feedback->classroom_id,
                /** `yes`, `maybe`, or `no` for a `learn_pilot` survey answer; null otherwise. */
                'survey_reuse' => $feedback->survey_reuse?->value,
                /** `fewer`, `same`, or `more` for a `learn_pilot` survey answer; null otherwise. */
                'survey_technical_questions' => $feedback->survey_question_trend?->value,
                'created_at' => $feedback->created_at?->toAtomString(),
            ])->all(),
        ];
    }
}
