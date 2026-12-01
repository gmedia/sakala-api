<?php

declare(strict_types=1);

namespace App\Services\Learn;

use App\Models\Classroom;
use App\Models\User;
use App\Notifications\Classroom\ClassroomInvitationNotification;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Sends a class invitation email once the transaction that made or renewed
 * the invitation commits (ADR-026). The notification is queued after commit
 * as well, so a rolled-back import mails nobody. A delivery problem is
 * reported, never raised: the invitation exists and can be sent again.
 * Callers check that email delivery is on before inviting (503
 * EMAIL_DELIVERY_UNAVAILABLE on the route).
 */
final class ClassroomInvitationMailer
{
    public function send(Classroom $classroom, string $hostName, User $teacher, string $address, string $token, DateTimeInterface $expiresAt): void
    {
        $mail = new ClassroomInvitationNotification(
            token: $token,
            classroomName: $classroom->name,
            hostName: $hostName,
            teacherName: $teacher->name,
            expiresAt: $expiresAt,
        );

        DB::afterCommit(static function () use ($address, $mail): void {
            try {
                Notification::route('mail', $address)->notify($mail);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }
}
