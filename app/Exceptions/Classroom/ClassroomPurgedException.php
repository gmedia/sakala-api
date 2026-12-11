<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/** The class's participant data was deleted (status `purged`): it can no longer change or start again. */
final class ClassroomPurgedException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_PURGED';

    public const STATUS = 409;

    public const DESCRIPTION = 'The class is `purged`: its participant data is deleted, so its settings and end date can no longer change and it cannot be ended or reopened. It can still be read and deleted.';

    public function __construct()
    {
        parent::__construct('Data peserta kelas ini sudah dihapus, jadi kelasnya tidak bisa diubah lagi.');
    }
}
