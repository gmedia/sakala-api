<?php

declare(strict_types=1);

namespace App\Actions\Abuse;

use App\Enums\AbuseReportCategory;
use App\Enums\AbuseReportEventType;
use App\Enums\AbuseReportSource;
use App\Enums\AbuseReportStatus;
use App\Enums\ProjectStatus;
use App\Exceptions\Abuse\AppealAlreadyOpenException;
use App\Exceptions\Abuse\AppealNotAvailableException;
use App\Models\AbuseReport;
use App\Models\Project;
use App\Models\User;
use App\Services\Abuse\AbuseReportJournal;
use App\Services\Abuse\SuspensionAppeals;
use App\Support\Abuse\AbuseReference;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * An owner or member of a suspended project asks for another look. Decided
 * under the project row lock, which lifting the suspension takes too, so an
 * appeal is never left open on a project that is not suspended.
 */
final class SubmitSuspensionAppealAction
{
    public function __construct(
        private readonly SuspensionAppeals $appeals,
        private readonly AbuseReportJournal $journal,
    ) {}

    /**
     * @throws AppealAlreadyOpenException
     * @throws AppealNotAvailableException
     * @throws AuthorizationException for an admin who is not one of the project's people
     */
    public function handle(User $user, Project $project, string $message): AbuseReport
    {
        return DB::transaction(function () use ($user, $project, $message): AbuseReport {
            // Before the project, as deleting the account takes them: the appeal refers to both.
            User::query()->whereKey($user->id)->sharedLock()->firstOrFail();

            /** @var Project $locked */
            $locked = Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();

            // The policy lets every admin through; an appeal comes from the project's own people.
            if ($locked->workspace?->projectManagers()->contains('id', $user->id) !== true) {
                throw new AuthorizationException;
            }

            $suspension = $locked->status === ProjectStatus::Suspended ? $locked->latestSuspendRequest : null;

            if ($suspension === null) {
                throw new AppealNotAvailableException;
            }

            // The unique index would refuse it as well; under the project lock this is exact.
            if (AbuseReport::query()->where('project_control_request_id', $suspension->id)->where('source', AbuseReportSource::Appeal)->open()->exists()) {
                throw new AppealAlreadyOpenException;
            }

            $now = now();
            $appeal = AbuseReport::query()->create([
                'reference' => AbuseReference::generate(),
                'source' => AbuseReportSource::Appeal,
                // What the suspension was about, for the admins' list.
                'category' => $this->appeals->reportsBehind($suspension->id)->first()->category ?? AbuseReportCategory::Other,
                'status' => AbuseReportStatus::New,
                'project_id' => $locked->id,
                'workspace_id' => $locked->workspace_id,
                'project_control_request_id' => $suspension->id,
                'appellant_id' => $user->id,
                'description' => $message,
                'first_seen_at' => $now,
                'last_seen_at' => $now,
            ]);

            $this->journal->record($appeal, null, AbuseReportEventType::Submitted);

            return $appeal;
        });
    }
}
