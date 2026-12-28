<?php

declare(strict_types=1);

namespace App\Actions\Legal;

use App\Data\Legal\LegalChangeAnnouncementResult;
use App\Data\Legal\LegalChangeData;
use App\Models\LegalChangeAnnouncement;
use App\Models\User;
use App\Notifications\Legal\LegalDocumentChangedNotification;
use App\Notifications\Legal\LegalDocumentsChangedNotification;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Queues one change email to every verified account, about each of the given
 * document versions it has not been told about. Each account gets a row per
 * version in `legal_change_announcements` and its email in one transaction, so
 * repeating a run, or running two at once, never announces a version to anyone
 * twice, and an email that failed to queue is tried again by the next run. The
 * emails go out spaced by `$intervalSeconds`, so the mail provider sees a
 * steady trickle rather than a burst.
 */
final class AnnounceLegalChangeAction
{
    private const CHUNK = 200;

    /**
     * @param  non-empty-list<LegalChangeData>  $changes  At most one per document, all in effect from $effectiveAt. Two
     *                                                    runs at once must agree on the order, or they can deadlock.
     */
    public function handle(
        array $changes,
        CarbonImmutable $effectiveAt,
        bool $dryRun = false,
        ?int $limit = null,
        int $intervalSeconds = 1,
    ): LegalChangeAnnouncementResult {
        $pending = $this->waiting($changes)->count();
        $alreadyAnnounced = $this->verified()->count() - $pending;
        $partlyAnnounced = count($changes) > 1 ? $this->waiting($changes)->where($this->toldOfAny($changes))->count() : 0;

        if ($dryRun || $pending === 0 || $limit === 0) {
            return new LegalChangeAnnouncementResult($alreadyAnnounced, $pending, 0, $partlyAnnounced);
        }

        $queued = 0;
        $start = CarbonImmutable::now();

        $this->waiting($changes)
            ->chunkById(self::CHUNK, function (Collection $users) use ($changes, $effectiveAt, $limit, $intervalSeconds, $start, &$queued): bool {
                foreach ($users as $user) {
                    if ($limit !== null && $queued >= $limit) {
                        return false;
                    }

                    if ($this->announce($user, $changes, $effectiveAt, $start->addSeconds($queued * $intervalSeconds))) {
                        $queued++;
                    }
                }

                return true;
            });

        return new LegalChangeAnnouncementResult($alreadyAnnounced, $pending, $queued, $partlyAnnounced);
    }

    /**
     * The email is about the versions this call recorded, so one that another
     * run, or an earlier email, already announced is left out of it.
     *
     * @param  non-empty-list<LegalChangeData>  $changes
     * @return bool False when nothing was left to announce.
     */
    private function announce(User $user, array $changes, CarbonImmutable $effectiveAt, CarbonImmutable $sendAt): bool
    {
        return DB::transaction(function () use ($user, $changes, $effectiveAt, $sendAt): bool {
            $new = array_values(array_filter($changes, static fn (LegalChangeData $change): bool => LegalChangeAnnouncement::query()->insertOrIgnore([
                'user_id' => $user->id,
                'document' => $change->document->value,
                'version' => $change->version,
                'queued_at' => now(),
            ]) === 1));

            if ($new === []) {
                return false;
            }

            $notification = count($new) === 1
                ? new LegalDocumentChangedNotification($new[0], $effectiveAt)
                : new LegalDocumentsChangedNotification($new, $effectiveAt);

            $user->notify($notification->delay($sendAt));

            return true;
        });
    }

    /** @return Builder<User> */
    private function verified(): Builder
    {
        return User::query()->whereNotNull('email_verified_at');
    }

    /**
     * Verified accounts not yet told about at least one of the versions.
     *
     * @param  non-empty-list<LegalChangeData>  $changes
     * @return Builder<User>
     */
    private function waiting(array $changes): Builder
    {
        return $this->verified()->where(function (Builder $query) use ($changes): void {
            foreach ($changes as $change) {
                $query->orWhereNotExists($this->announcement($change));
            }
        });
    }

    /**
     * @param  non-empty-list<LegalChangeData>  $changes
     * @return Closure(Builder<User>): void
     */
    private function toldOfAny(array $changes): Closure
    {
        return function (Builder $query) use ($changes): void {
            foreach ($changes as $change) {
                $query->orWhereExists($this->announcement($change));
            }
        };
    }

    /** @return Closure(QueryBuilder): void */
    private function announcement(LegalChangeData $change): Closure
    {
        return static function (QueryBuilder $query) use ($change): void {
            $query->selectRaw('1')
                ->from('legal_change_announcements')
                ->whereColumn('legal_change_announcements.user_id', 'users.id')
                ->where('legal_change_announcements.document', $change->document->value)
                ->where('legal_change_announcements.version', $change->version);
        };
    }
}
