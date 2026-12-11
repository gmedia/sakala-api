<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Enums\ClassroomStatus;
use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Exceptions\Classroom\ClassroomPurgedException;
use App\Models\Classroom;
use App\Models\User;
use App\Services\Learn\ClassroomLifecycle;

/**
 * A teacher ends a class before its `ends_at` (ADR-026, design section 8):
 * `ends_at` becomes now and the class is archived exactly as the sweep
 * archives it at its end (ClassroomLifecycle), so `purge_at` counts
 * `archive_days` from now. The teacher can bring it back by moving `ends_at`
 * into the future (UpdateClassroomAction) until it is purged.
 */
final class EndClassroomAction
{
    public function __construct(
        private readonly ClassroomLifecycle $lifecycle,
    ) {}

    /**
     * @throws ClassroomArchivedException when the class has already ended
     * @throws ClassroomPurgedException when its participant data is gone
     */
    public function handle(User $actor, Classroom $classroom): Classroom
    {
        $archived = $this->lifecycle->archive($classroom->id, $actor, early: true);

        if ($archived !== null) {
            return $archived;
        }

        // Not active under the lock: say which end it already reached.
        throw $classroom->refresh()->status === ClassroomStatus::Purged
            ? new ClassroomPurgedException
            : new ClassroomArchivedException;
    }
}
