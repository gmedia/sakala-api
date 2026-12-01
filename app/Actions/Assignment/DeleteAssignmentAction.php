<?php

declare(strict_types=1);

namespace App\Actions\Assignment;

use App\Models\Assignment;
use App\Models\Classroom;
use App\Models\User;
use App\Support\Learn\AssignmentAudit;
use Illuminate\Support\Facades\DB;

/**
 * Deletes an assignment with its submissions and checks (foreign keys
 * cascade). The linked projects stay in the participants' seats, free to be
 * linked again. Allowed after the class ended too, so a teacher can tidy up.
 */
final class DeleteAssignmentAction
{
    public function handle(User $actor, Assignment $assignment): void
    {
        DB::transaction(function () use ($actor, $assignment): void {
            Classroom::query()->whereKey($assignment->classroom_id)->lockForUpdate()->firstOrFail();

            AssignmentAudit::record($actor, 'assignment.deleted', $assignment, [
                'submissions' => $assignment->submissions()->whereNotNull('submitted_at')->count(),
            ]);

            $assignment->delete();
        });
    }
}
