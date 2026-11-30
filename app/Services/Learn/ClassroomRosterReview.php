<?php

declare(strict_types=1);

namespace App\Services\Learn;

use App\Data\Classroom\ClassroomRosterFileData;
use App\Data\Classroom\ClassroomRosterReviewData;
use App\Data\Classroom\ClassroomRosterRowData;
use App\Data\Classroom\ClassroomRosterRowResultData;
use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\ClassroomRosterIssue;
use App\Enums\ClassroomRosterRowStatus;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Checks a CSV roster against a class (ADR-026, design section 5): each row
 * is ready, skipped (already on the roster), or invalid with its issues.
 * The preview runs it without a lock; the import runs it again under the
 * class row lock and invites the ready rows only.
 *
 * Addresses are compared lower-cased and trimmed, the same canonical form
 * the partial unique index sees. Rows sharing an address or a student number
 * inside the file are both left out: which one is right is the teacher's
 * call.
 */
final class ClassroomRosterReview
{
    public function __construct(
        private readonly ClassroomRules $rules,
    ) {}

    public function review(Classroom $classroom, ClassroomRosterFileData $file): ClassroomRosterReviewData
    {
        $asksNumber = $classroom->asks_student_number;
        $rows = array_map(fn (ClassroomRosterRowData $row): array => [
            'row' => $row,
            'email' => Str::lower($row->email),
            'number' => $asksNumber && $row->studentNumber !== '' ? $row->studentNumber : null,
        ], $file->rows);

        $emailCounts = array_count_values(array_filter(array_column($rows, 'email'), static fn (string $email): bool => $email !== ''));
        $numberCounts = array_count_values(array_filter(array_column($rows, 'number'), static fn (?string $number): bool => $number !== null));
        $roster = $this->rosterOf($classroom);

        $results = [];

        foreach ($rows as ['row' => $row, 'email' => $email, 'number' => $number]) {
            $issues = $this->rowIssues($row, $email, $number);

            if ($email !== '' && ($emailCounts[$email] ?? 0) > 1) {
                $issues[] = ClassroomRosterIssue::DuplicateEmail;
            }

            if ($number !== null && ($numberCounts[$number] ?? 0) > 1) {
                $issues[] = ClassroomRosterIssue::DuplicateStudentNumber;
            }

            if ($number !== null && isset($roster['numbers'][$number]) && ! in_array($email, $roster['numbers'][$number], true)) {
                $issues[] = ClassroomRosterIssue::StudentNumberTaken;
            }

            if ($issues === []) {
                if (isset($roster['participants'][$email])) {
                    $issues[] = ClassroomRosterIssue::AlreadyParticipant;
                } elseif (isset($roster['invited'][$email])) {
                    $issues[] = ClassroomRosterIssue::AlreadyInvited;
                }
            }

            $status = match (true) {
                $issues === [] => ClassroomRosterRowStatus::Ready,
                $issues[0]->skips() => ClassroomRosterRowStatus::Skipped,
                default => ClassroomRosterRowStatus::Invalid,
            };

            $results[] = new ClassroomRosterRowResultData(
                line: $row->line,
                name: $row->name,
                email: $email,
                studentNumber: $asksNumber && $row->studentNumber !== '' ? $row->studentNumber : null,
                status: $status,
                issues: $issues,
            );
        }

        $max = $this->rules->maxParticipantsFor($classroom->host()->firstOrFail());

        return new ClassroomRosterReviewData(
            delimiter: $file->delimiter,
            rows: $results,
            placesLeft: max(0, $max - $this->rules->heldPlacesIn($classroom)),
            maxParticipants: $max,
        );
    }

    /** @return list<ClassroomRosterIssue> */
    private function rowIssues(ClassroomRosterRowData $row, string $email, ?string $number): array
    {
        if ($row->malformed) {
            return [ClassroomRosterIssue::Malformed];
        }

        $issues = [];

        if ($row->name === '') {
            $issues[] = ClassroomRosterIssue::NameMissing;
        } elseif (mb_strlen($row->name) > ClassroomRules::INVITED_NAME_MAX_LENGTH) {
            $issues[] = ClassroomRosterIssue::NameTooLong;
        }

        if ($email === '') {
            $issues[] = ClassroomRosterIssue::EmailMissing;
        } elseif (Validator::make(['email' => $email], ['email' => ['email:rfc', 'max:'.ClassroomRules::INVITED_EMAIL_MAX_LENGTH]])->fails()) {
            $issues[] = ClassroomRosterIssue::EmailInvalid;
        }

        if ($number !== null && (mb_strlen($number) > ClassroomRules::STUDENT_NUMBER_MAX_LENGTH || preg_match(ClassroomRules::STUDENT_NUMBER_PATTERN, $number) !== 1)) {
            $issues[] = ClassroomRosterIssue::StudentNumberInvalid;
        }

        return $issues;
    }

    /**
     * Who is on the class's roster already, by lower-cased address: active
     * participants (the address they were invited with, and the one they sign
     * in with), invitations live or expired, and the addresses each student
     * number belongs to.
     *
     * @return array{participants: array<string, true>, invited: array<string, true>, numbers: array<string, list<string>>}
     */
    private function rosterOf(Classroom $classroom): array
    {
        $roster = ['participants' => [], 'invited' => [], 'numbers' => []];

        ClassroomEnrollment::query()
            ->where('classroom_id', $classroom->id)
            ->whereIn('status', [ClassroomEnrollmentStatus::Active, ClassroomEnrollmentStatus::Invited])
            ->with('user:id,email')
            ->orderBy('id')
            ->get(['id', 'user_id', 'status', 'invited_email', 'student_number'])
            ->each(function (ClassroomEnrollment $enrollment) use (&$roster): void {
                $emails = array_values(array_unique(array_filter([
                    $enrollment->invited_email,
                    $enrollment->user === null ? null : Str::lower($enrollment->user->email),
                ])));
                $set = $enrollment->status === ClassroomEnrollmentStatus::Active ? 'participants' : 'invited';

                foreach ($emails as $email) {
                    $roster[$set][$email] = true;
                }

                if ($enrollment->student_number !== null) {
                    $roster['numbers'][$enrollment->student_number] = [...($roster['numbers'][$enrollment->student_number] ?? []), ...$emails];
                }
            });

        return $roster;
    }
}
