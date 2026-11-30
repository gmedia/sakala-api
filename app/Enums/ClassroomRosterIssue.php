<?php

declare(strict_types=1);

namespace App\Enums;

/** Why a CSV roster row is skipped or invalid (ADR-026, design section 5). */
enum ClassroomRosterIssue: string
{
    /** The row has more cells than the header. */
    case Malformed = 'malformed';

    case NameMissing = 'name_missing';

    /** Longer than 120 characters. */
    case NameTooLong = 'name_too_long';

    /** Holds a control character, a line break, or an invisible formatting or bidirectional mark. */
    case NameInvalid = 'name_invalid';

    case EmailMissing = 'email_missing';

    /**
     * Not an address under Laravel's `email:rfc`, longer than 254 characters,
     * or with a domain that has no dot or is an IP address.
     */
    case EmailInvalid = 'email_invalid';

    /** Not 1 to 32 letters, digits, dots, or hyphens. Only checked when the class asks for one. */
    case StudentNumberInvalid = 'student_number_invalid';

    /** The same address is on another row of the file: both rows are left out. */
    case DuplicateEmail = 'duplicate_email';

    /** The same student number is on another row of the file: both rows are left out. */
    case DuplicateStudentNumber = 'duplicate_student_number';

    /**
     * A participant or invitation of the class already has this student number,
     * and was not invited from a CSV with this address.
     */
    case StudentNumberTaken = 'student_number_taken';

    /** Skipped: an invitation of the class, live or expired, already has this address. */
    case AlreadyInvited = 'already_invited';

    /**
     * Skipped: an active participant was invited from a CSV with this address.
     * The address an account signs in with is never compared.
     */
    case AlreadyParticipant = 'already_participant';

    public function skips(): bool
    {
        return $this === self::AlreadyInvited || $this === self::AlreadyParticipant;
    }
}
