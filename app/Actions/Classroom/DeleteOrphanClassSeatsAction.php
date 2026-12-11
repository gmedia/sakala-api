<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Data\Classroom\OrphanClassSeatsData;
use App\Enums\WorkspaceType;
use App\Exceptions\Bucket\BucketBusyException;
use App\Exceptions\Database\DatabaseBusyException;
use App\Exceptions\Valkey\ValkeyBusyException;
use App\Models\AuditEvent;
use App\Models\ClassroomEnrollment;
use App\Models\Workspace;
use App\Services\Learn\ClassroomRules;
use App\Services\Workspace\WorkspaceContentEraser;
use App\Support\Workspace\WorkspaceAudit;
use Carbon\CarbonImmutable;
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
 * The owner was told when the seat goes (`seat_deletes_at` in the
 * `classroom.participant_removed` audit) and may move projects out until
 * then, so a seat that still holds something waits for that date unless
 * $force. An empty seat goes at once. Nothing is deleted while
 * SAKALA_CLASSROOM_PURGE_PAUSED is on.
 *
 * Idempotent: a seat deleted already is not found again, and a seat with a
 * resource a node is still creating (BUSY) stays for the next run. Each seat
 * is checked again under its row lock, so a seat an enrollment points to is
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

    public function handle(bool $dryRun = false, bool $force = false): OrphanClassSeatsData
    {
        $result = new OrphanClassSeatsData;
        $now = CarbonImmutable::now();
        $waits = [];

        foreach ($this->orphans()->pluck('id')->all() as $id) {
            $seatId = (string) $id;
            $holds = $this->content->holdsContent([$seatId]);
            $deletesAt = $this->announcedDeletion($seatId);
            $result->found[] = ['id' => $seatId, 'holds_content' => $holds, 'deletes_at' => $deletesAt?->toAtomString()];
            $waits[$seatId] = $holds && ! $force && $deletesAt?->isAfter($now) === true;
        }

        if ($dryRun) {
            return $result;
        }

        if (ClassroomRules::purgePaused()) {
            $result->purgePaused = true;

            return $result;
        }

        foreach ($waits as $seatId => $wait) {
            if ($wait) {
                $result->waiting++;

                continue;
            }

            try {
                $this->delete($seatId, $result);
            } catch (DatabaseBusyException|BucketBusyException|ValkeyBusyException) {
                $result->pending++;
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

    /** The `seat_deletes_at` the owner was told when last removed from the class of $seatId. */
    private function announcedDeletion(string $seatId): ?CarbonImmutable
    {
        /** @var array<string, mixed>|null $metadata */
        $metadata = AuditEvent::query()
            ->where('action', 'classroom.participant_removed')
            ->where('metadata->seat_workspace_id', $seatId)
            ->orderByDesc('id')
            ->value('metadata');

        $deletesAt = $metadata['seat_deletes_at'] ?? null;

        return is_string($deletesAt) ? CarbonImmutable::parse($deletesAt)->utc() : null;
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
