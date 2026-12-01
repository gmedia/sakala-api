<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/**
 * A teacher removed the participant (ADR-026, slice A5). Their class seat
 * stays for a while so its projects can move to the personal workspace, but
 * nothing new is deployed or created in it, and the class link does not let
 * them back in: only a new invitation from a teacher does.
 */
final class ClassroomParticipantRemovedException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_PARTICIPANT_REMOVED';

    public const STATUS = 409;

    public const DESCRIPTION = 'A teacher removed this participant from the class. In their class seat, deploying and creating projects, databases, buckets, and Valkey stores are refused; waking, reading, and moving a project to the personal workspace (`POST app/projects/{project}/move-to-personal`) still work until the seat is deleted. Joining through the class link is refused too; a new invitation from a teacher still works.';

    /** Deploying or creating something in the removed participant's seat. */
    public const MESSAGE_SEAT = 'Kamu sudah dikeluarkan dari kelas ini, jadi ruang peserta ini tidak bisa dipakai untuk deploy lagi. Pindahkan proyekmu ke workspace pribadi sebelum ruang ini dihapus.';

    /** Joining again through the class link. */
    public const MESSAGE_JOIN = 'Kamu sudah dikeluarkan dari kelas ini, jadi tautan kelas tidak bisa dipakai untuk bergabung lagi. Kalau kamu memang perlu kembali, minta pengajar mengundangmu lagi.';

    private function __construct(string $message)
    {
        parent::__construct($message);
    }

    public static function forSeat(): self
    {
        return new self(self::MESSAGE_SEAT);
    }

    public static function forJoin(): self
    {
        return new self(self::MESSAGE_JOIN);
    }
}
