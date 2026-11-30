<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/**
 * Every participant place of the class is taken. The code is the same on
 * every path; the message speaks to whoever called: a participant joining
 * cannot change the limit, a teacher importing or resending can free places.
 */
final class ClassroomFullException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_FULL';

    public const STATUS = 422;

    public const CONTEXT = ['limit' => 'integer'];

    public const DESCRIPTION = 'The class has `limit` places taken, all its host allows: active participants and invitations that have not expired. Counted under the class row lock, so two joins or imports cannot both take the last place. Nothing was created. The message speaks to the participant on joining and to the teacher on importing or resending.';

    /** Joining through a link or an invitation: the participant can only ask the teacher. */
    public const MESSAGE_JOIN = 'Kelas ini sudah penuh. Hubungi pengajarmu.';

    /** Importing a CSV roster whose ready rows do not fit the places left. */
    public const MESSAGE_IMPORT = 'Tempat di kelas ini tidak cukup untuk semua baris yang siap diundang, jadi belum ada yang diundang. Kurangi baris di file, cabut undangan yang tidak dipakai, atau minta admin Sakala menaikkan batas peserta kelas.';

    /** Sending an expired invitation again, which needs a free place. */
    public const MESSAGE_RESEND = 'Kelas ini sudah penuh, jadi undangan yang kedaluwarsa belum bisa dikirim ulang. Cabut undangan lain yang tidak dipakai, atau minta admin Sakala menaikkan batas peserta kelas.';

    private function __construct(
        public readonly int $limit,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function forJoin(int $limit): self
    {
        return new self($limit, self::MESSAGE_JOIN);
    }

    public static function forImport(int $limit): self
    {
        return new self($limit, self::MESSAGE_IMPORT);
    }

    public static function forResend(int $limit): self
    {
        return new self($limit, self::MESSAGE_RESEND);
    }

    /** @return array{limit: int} */
    public function context(): array
    {
        return ['limit' => $this->limit];
    }
}
