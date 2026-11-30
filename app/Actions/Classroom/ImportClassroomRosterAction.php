<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Data\Classroom\ClassroomRosterImportData;
use App\Enums\ClassroomEnrollmentSource;
use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\ClassroomRosterRowStatus;
use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Exceptions\Classroom\ClassroomFullException;
use App\Exceptions\Classroom\ClassroomInviteRateLimitedException;
use App\Exceptions\Classroom\ClassroomRosterInvalidException;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\User;
use App\Services\Learn\ClassroomInvitationMailer;
use App\Services\Learn\ClassroomInviteThrottle;
use App\Services\Learn\ClassroomRosterParser;
use App\Services\Learn\ClassroomRosterReview;
use App\Services\Learn\ClassroomRules;
use App\Support\Learn\ClassroomAudit;
use Illuminate\Support\Facades\DB;

/**
 * Invites the ready rows of a CSV roster (ADR-026, design section 5): each
 * becomes an `invited` enrollment with its own token, valid
 * ClassroomRules::INVITATION_TTL_DAYS days, and gets an invitation email
 * once the transaction commits.
 *
 * The file is checked again under the class row lock, so two imports at once
 * run one after the other and the second skips what the first invited; the
 * partial unique index on (class, address) is the last line. All or nothing:
 * when the ready rows do not fit in the places left (CLASSROOM_FULL) or the
 * emails would pass a daily limit (CLASSROOM_INVITE_RATE_LIMITED), nobody is
 * invited. Importing the same file again invites nobody twice.
 */
final class ImportClassroomRosterAction
{
    public function __construct(
        private readonly ClassroomRosterParser $parser,
        private readonly ClassroomRosterReview $review,
        private readonly ClassroomInviteThrottle $throttle,
        private readonly ClassroomInvitationMailer $mailer,
    ) {}

    /**
     * @throws ClassroomArchivedException
     * @throws ClassroomRosterInvalidException
     * @throws ClassroomFullException
     * @throws ClassroomInviteRateLimitedException
     */
    public function handle(User $actor, Classroom $classroom, string $contents): ClassroomRosterImportData
    {
        // Before the lock: a file that cannot be read needs no lock.
        $file = $this->parser->parse($contents);

        return DB::transaction(function () use ($actor, $classroom, $file): ClassroomRosterImportData {
            /** @var Classroom $locked */
            $locked = Classroom::query()->whereKey($classroom->id)->lockForUpdate()->firstOrFail();

            if (! $locked->acceptsParticipants()) {
                throw new ClassroomArchivedException;
            }

            $review = $this->review->review($locked, $file);
            $ready = $review->rowsWith(ClassroomRosterRowStatus::Ready);

            if (! $review->fits()) {
                throw new ClassroomFullException($review->maxParticipants);
            }

            $this->throttle->attemptBatch($locked, count($ready));

            $hostName = $locked->host()->firstOrFail()->name;
            $expiresAt = now()->toImmutable()->addDays(ClassroomRules::INVITATION_TTL_DAYS);

            foreach ($ready as $row) {
                $token = ClassroomRules::newToken();

                ClassroomEnrollment::query()->create([
                    'classroom_id' => $locked->id,
                    'status' => ClassroomEnrollmentStatus::Invited,
                    'source' => ClassroomEnrollmentSource::Csv,
                    'invited_name' => $row->name,
                    'invited_email' => $row->email,
                    'student_number' => $row->studentNumber,
                    'invite_token_hash' => Classroom::hashToken($token),
                    'invite_expires_at' => $expiresAt,
                    'invited_at' => now(),
                ]);

                $this->mailer->send($locked, $hostName, $actor, $row->email, $token, $expiresAt);
            }

            $result = new ClassroomRosterImportData(
                invited: count($ready),
                skipped: $review->count(ClassroomRosterRowStatus::Skipped),
                invalid: $review->count(ClassroomRosterRowStatus::Invalid),
            );

            // Counts only: no name, address, or student number in the audit trail.
            ClassroomAudit::record($actor, 'classroom.roster_imported', $locked, [
                'invited' => $result->invited,
                'skipped' => $result->skipped,
                'invalid' => $result->invalid,
            ]);

            return $result;
        });
    }
}
