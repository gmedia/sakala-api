<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Data\Notification\ProjectAlertMailData;
use App\Enums\NotificationCategory;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\Project\ProjectAlertMailNotification;
use App\Notifications\UserAlertNotification;
use Closure;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Delivers in-app notifications and emails after the surrounding transaction
 * commits, so a rollback never leaves a notification about something that did
 * not happen. For a project, finding the recipients and reading their
 * preferences also waits for the commit: a heartbeat or request must never
 * fail, or roll back its own writes, because of who gets told. A problem
 * there or in delivery is reported, never raised.
 */
final class UserNotifier
{
    public function __construct(
        private readonly ProjectAlertMailCoalescer $coalescer,
    ) {}

    /**
     * A project whose owner deleted the account has nobody left to tell. A
     * mandatory notice ignores the preference: the owner of a suspended project
     * must learn why even with that category switched off.
     */
    public function send(
        ?User $user,
        NotificationCategory $category,
        string $title,
        string $message,
        ?string $projectId = null,
        ?string $deploymentId = null,
        bool $mandatory = false,
        ?string $invitationId = null,
        ?string $workspaceId = null,
    ): void {
        if ($user === null || (! $mandatory && ! $user->wantsNotification($category))) {
            return;
        }

        DB::afterCommit(static function () use ($user, $category, $title, $message, $projectId, $deploymentId, $invitationId, $workspaceId): void {
            self::deliver($user, new UserAlertNotification($category, $title, $message, $projectId, $deploymentId, $invitationId, $workspaceId));
        });
    }

    /**
     * Notifies the people who can act on the project: its workspace's owners and
     * members (in a personal workspace, the owner). Viewers only read, so they
     * are left out. With $preferred, only that person is told while they can
     * still act on the project, for news about their own deployment.
     */
    public function sendToProject(
        Project $project,
        NotificationCategory $category,
        string $title,
        string $message,
        ?string $deploymentId = null,
        bool $mandatory = false,
        ?User $preferred = null,
    ): void {
        DB::afterCommit(function () use ($project, $category, $title, $message, $deploymentId, $mandatory, $preferred): void {
            try {
                $recipients = $this->projectRecipients($project, $preferred)
                    ->filter(static fn (User $user): bool => $mandatory || $user->wantsNotification($category));
            } catch (Throwable $exception) {
                report($exception);

                return;
            }

            foreach ($recipients as $user) {
                self::deliver($user, new UserAlertNotification($category, $title, $message, $project->id, $deploymentId));
            }
        });
    }

    /**
     * Empty for a project whose workspace is gone: nobody is left to tell.
     *
     * @return Collection<int, User>
     */
    public function projectRecipients(Project $project, ?User $preferred = null): Collection
    {
        $managers = $project->loadMissing('workspace')->workspace?->projectManagers();

        if ($managers === null) {
            return new Collection;
        }

        if ($preferred !== null && $managers->contains('id', $preferred->id)) {
            return new Collection([$managers->firstWhere('id', $preferred->id)]);
        }

        return new Collection($managers->all());
    }

    /**
     * Emails a project alert to the person behind it (who asked for the
     * deployment, or who a push deploys as) while they can still act on the
     * project, and to the workspace's owners; never to viewers. Each of them
     * gets it only with email on for its category and a verified address, and
     * at most once per coalescing window. Independent of the in-app
     * notification, which keeps its own recipients and preference.
     *
     * The recipients are found after the commit, like the in-app ones.
     * $afterSent runs after the commit when the email went to at least one
     * recipient, that is, not every one was held back by the coalescer.
     *
     * @param  (Closure(): void)|null  $afterSent
     */
    public function emailProject(Project $project, ProjectAlertMailData $alert, ?User $requester = null, ?Closure $afterSent = null): void
    {
        if (! config('sakala.email_delivery_enabled')) {
            return;
        }

        DB::afterCommit(function () use ($project, $alert, $requester, $afterSent): void {
            $category = $alert->alert->category();

            try {
                $recipients = $this->emailRecipients($project, $requester)
                    ->filter(static fn (User $user): bool => $user->email_verified_at !== null && $user->wantsNotificationEmail($category));
            } catch (Throwable $exception) {
                report($exception);

                return;
            }

            $sent = false;

            foreach ($recipients as $user) {
                try {
                    $heldBack = $this->coalescer->claim($user, $alert->projectId, $alert->alert);

                    if ($heldBack !== null) {
                        $user->notify(new ProjectAlertMailNotification($alert, $heldBack));
                        $sent = true;
                    }
                } catch (Throwable $exception) {
                    report($exception);
                }
            }

            if ($sent && $afterSent !== null) {
                try {
                    $afterSent();
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        });
    }

    /**
     * The workspace's owners, plus the requester while they are an owner or a
     * member there. Empty for a project whose workspace is gone.
     *
     * @return Collection<int, User>
     */
    public function emailRecipients(Project $project, ?User $requester = null): Collection
    {
        $workspace = $project->loadMissing('workspace')->workspace;

        if ($workspace === null) {
            return new Collection;
        }

        $recipients = new Collection($workspace->owners()->all());

        if ($requester !== null
            && ! $recipients->contains('id', $requester->id)
            && $workspace->roleOf($requester)?->managesProjects() === true) {
            $recipients->prepend($requester);
        }

        return $recipients;
    }

    /**
     * Emails a notice about the workspace itself to its owners who left email
     * on for the category and verified their address. The caller decides how
     * often. Members and viewers get no such email.
     */
    public function emailOwners(Workspace $workspace, NotificationCategory $category, Notification $notification): void
    {
        if (! config('sakala.email_delivery_enabled')) {
            return;
        }

        DB::afterCommit(function () use ($workspace, $category, $notification): void {
            try {
                $recipients = $workspace->owners()
                    ->filter(static fn (User $user): bool => $user->email_verified_at !== null && $user->wantsNotificationEmail($category));
            } catch (Throwable $exception) {
                report($exception);

                return;
            }

            foreach ($recipients as $user) {
                self::deliver($user, $notification);
            }
        });
    }

    /** A delivery problem is reported, never raised. */
    private static function deliver(User $user, Notification $notification): void
    {
        try {
            $user->notify($notification);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
