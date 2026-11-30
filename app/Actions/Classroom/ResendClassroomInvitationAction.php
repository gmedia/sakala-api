<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Exceptions\Classroom\ClassroomFullException;
use App\Exceptions\Classroom\ClassroomInviteRateLimitedException;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\User;
use App\Services\Learn\ClassroomInvitationMailer;
use App\Services\Learn\ClassroomInviteReservation;
use App\Services\Learn\ClassroomInviteThrottle;
use App\Services\Learn\ClassroomRules;
use App\Support\Learn\ClassroomAudit;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sends an invitation again (ADR-026, design section 5, "Kirim ulang"): a new
 * token and a new expiry ClassroomRules::INVITATION_TTL_DAYS days ahead; the
 * old token stops working at once. An expired invitation no longer holds a
 * place, so sending it again counts the participant limit first. Each
 * address gets at most a few invitation emails a day.
 */
final class ResendClassroomInvitationAction
{
    public function __construct(
        private readonly ClassroomRules $rules,
        private readonly ClassroomInviteThrottle $throttle,
        private readonly ClassroomInvitationMailer $mailer,
    ) {}

    /**
     * @throws ClassroomArchivedException
     * @throws ClassroomFullException
     * @throws ClassroomInviteRateLimitedException
     */
    public function handle(User $actor, Classroom $classroom, ClassroomEnrollment $invitation): ClassroomEnrollment
    {
        $reservation = ClassroomInviteReservation::none();

        try {
            return DB::transaction(function () use ($actor, $classroom, $invitation, &$reservation): ClassroomEnrollment {
                /** @var Classroom $locked */
                $locked = Classroom::query()->whereKey($classroom->id)->lockForUpdate()->firstOrFail();

                // Accepted or revoked meanwhile: the same 404 as an unknown ID.
                /** @var ClassroomEnrollment $row */
                $row = $locked->invitations()->whereKey($invitation->id)->lockForUpdate()->firstOrFail();

                if (! $locked->acceptsParticipants()) {
                    throw new ClassroomArchivedException;
                }

                if ($row->invite_expires_at?->isFuture() !== true) {
                    $limit = $this->rules->maxParticipantsFor($locked->host()->firstOrFail());

                    if ($this->rules->heldPlacesIn($locked) >= $limit) {
                        throw ClassroomFullException::forResend($limit);
                    }
                }

                $reservation = $this->throttle->attempt($locked, [(string) $row->invited_email]);

                $token = ClassroomRules::newToken();
                $expiresAt = now()->toImmutable()->addDays(ClassroomRules::INVITATION_TTL_DAYS);

                $row->update([
                    'invite_token_hash' => Classroom::hashToken($token),
                    'invite_expires_at' => $expiresAt,
                    'invited_at' => now(),
                ]);

                $this->mailer->send($locked, $locked->host()->firstOrFail()->name, $actor, (string) $row->invited_email, $token, $expiresAt);

                ClassroomAudit::record($actor, 'classroom.invitation_resent', $locked, ['enrollment_id' => $row->id]);

                return $row;
            });
        } catch (Throwable $exception) {
            $reservation->release();

            throw $exception;
        }
    }
}
