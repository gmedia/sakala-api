<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Data\Classroom\OrphanClassSeatsData;
use App\Enums\WorkspaceType;
use App\Models\ClassroomEnrollment;
use App\Models\Workspace;
use App\Services\Workspace\WorkspaceContentEraser;
use App\Support\Workspace\WorkspaceAudit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Deletes class seats that no enrollment points to any more (ADR-026). Until
 * DeleteClassroomAction erased removed participants' seats, deleting a class
 * left them behind: the sweep reaches a seat only through its enrollment, so
 * nothing would ever delete them, and their owner could neither delete nor
 * leave them. Such a seat goes the way the sweep deletes any seat
 * (WorkspaceContentEraser): projects through the normal delete path,
 * databases, buckets, and Valkey stores dropped on their nodes, then the
 * seat and its memberships.
 *
 * Idempotent: a seat whose resources a node is still dropping stays for the
 * next run, and a seat deleted already is not found again. Each seat is
 * checked again under its row lock, so a seat an enrollment points to is
 * never deleted. Production never had Learn on, so it holds none.
 */
final class DeleteOrphanClassSeatsAction
{
    /** `actor_id` in the audit trail of what this deletes. */
    public const ACTOR_ID = 'artisan:classrooms-delete-orphan-seats';

    /** Audit `reason`. */
    public const REASON = 'orphan_class_seat';

    public function __construct(
        private readonly WorkspaceContentEraser $content,
    ) {}

    public function handle(bool $dryRun = false): OrphanClassSeatsData
    {
        $result = new OrphanClassSeatsData;
        $result->found = array_values(array_map(strval(...), $this->orphans()->pluck('id')->all()));

        if ($dryRun) {
            return $result;
        }

        foreach ($result->found as $seatId) {
            try {
                $this->delete($seatId, $result);
            } catch (Throwable $exception) {
                report($exception);
                $result->failed++;
            }
        }

        return $result;
    }

    private function delete(string $seatId, OrphanClassSeatsData $result): void
    {
        $this->content->requestDeletion([$seatId], self::ACTOR_ID, self::REASON);

        DB::transaction(function () use ($seatId, $result): void {
            /** @var Workspace|null $seat */
            $seat = $this->orphans()->whereKey($seatId)->lockForUpdate()->first();

            if ($seat === null) {
                return;
            }

            if ($this->content->holdsContent([$seat->id])) {
                $result->pending++;

                return;
            }

            $this->content->releaseDeletedProjects([$seat->id]);
            WorkspaceAudit::record(null, 'workspace.deleted', $seat, ['reason' => self::REASON, 'type' => WorkspaceType::ClassSeat->value]);
            $seat->delete();
            $result->deleted++;
        });
    }

    /** @return Builder<Workspace> */
    private function orphans(): Builder
    {
        return Workspace::query()
            ->where('type', WorkspaceType::ClassSeat)
            ->whereNotIn('id', ClassroomEnrollment::query()->select('seat_workspace_id')->whereNotNull('seat_workspace_id'))
            ->orderBy('id');
    }
}
