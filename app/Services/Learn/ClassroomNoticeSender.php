<?php

declare(strict_types=1);

namespace App\Services\Learn;

use App\Enums\NotificationCategory;
use App\Models\User;
use App\Notifications\Classroom\ClassroomLifecycleNotification;
use App\Services\Notification\UserNotifier;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Tells a participant about the end of their class (ADR-026, slice A5): an
 * in-app notification and an email, both after the surrounding transaction
 * commits, so a rolled-back step never announces itself. They are mandatory,
 * like a suspension notice: a participant who switched workspace
 * notifications off must still learn that their projects will be deleted.
 * Email goes only while the installation can send it; a delivery problem is
 * reported, never raised, because the step has already happened.
 */
final class ClassroomNoticeSender
{
    public function __construct(
        private readonly UserNotifier $notifier,
    ) {}

    public function send(?User $participant, ?string $seatWorkspaceId, ClassroomLifecycleNotification $notice): void
    {
        if ($participant === null) {
            return;
        }

        $this->notifier->send(
            user: $participant,
            category: NotificationCategory::Workspace,
            title: $notice->title(),
            message: $notice->summary(),
            mandatory: true,
            workspaceId: $seatWorkspaceId,
        );

        if (! config('sakala.email_delivery_enabled')) {
            return;
        }

        DB::afterCommit(static function () use ($participant, $notice): void {
            try {
                $participant->notify($notice);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }
}
