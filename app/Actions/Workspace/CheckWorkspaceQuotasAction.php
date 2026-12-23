<?php

declare(strict_types=1);

namespace App\Actions\Workspace;

use App\Data\Workspace\QuotaGaugeData;
use App\Enums\NotificationCategory;
use App\Enums\QuotaLevel;
use App\Models\Workspace;
use App\Models\WorkspaceQuotaState;
use App\Notifications\Workspace\QuotaNoticeMailNotification;
use App\Services\Notification\UserNotifier;
use App\Services\Workspace\QuotaNoticePolicy;
use App\Services\Workspace\WorkspaceQuotaGauges;
use App\Support\Database\RowLock;
use App\Support\Database\TransactionRetry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Tells the people of a workspace, once per crossing, that a quota is nearly
 * or fully used. QuotaNoticePolicy decides what is news.
 *
 * Everything that crossed since the last run is one notification per person
 * and one email per workspace. A workspace gets at most one email per
 * `sakala.notifications.email_coalesce_minutes`; what crosses meanwhile waits
 * and goes along in the next one, unless it cleared by then.
 *
 * The figures are read before the workspace row is locked, so a deployment
 * never waits for them. The lock makes two runs take turns, and the second
 * finds what the first recorded.
 */
final class CheckWorkspaceQuotasAction
{
    private const CHUNK_SIZE = 100;

    /** A workspace first seen within this long of its creation has no past to be silent about. */
    private const NEW_WORKSPACE_HOURS = 24;

    public function __construct(
        private readonly WorkspaceQuotaGauges $gauges,
        private readonly QuotaNoticePolicy $policy,
        private readonly UserNotifier $notifier,
    ) {}

    /** @return array{checked: int, notified: int, emailed: int, failed: int} Workspaces. */
    public function handle(): array
    {
        $result = ['checked' => 0, 'notified' => 0, 'emailed' => 0, 'failed' => 0];

        foreach ($this->workspacesToCheck()->lazyById(self::CHUNK_SIZE) as $workspace) {
            try {
                $gauges = $this->gauges->for($workspace);
                [$notified, $emailed] = DB::transaction(fn (): array => $this->check($workspace->id, $gauges), TransactionRetry::ATTEMPTS);
            } catch (Throwable $exception) {
                // One workspace must not keep the others from being told.
                report($exception);
                $result['failed']++;

                continue;
            }

            $result['checked']++;
            $result['notified'] += (int) $notified;
            $result['emailed'] += (int) $emailed;
        }

        return $result;
    }

    /**
     * Forgets everything seen, for while the notices are off. Turning them on
     * again then starts silently instead of telling what happened meanwhile.
     */
    public function forget(): int
    {
        return WorkspaceQuotaState::query()->delete();
    }

    /**
     * Workspaces that hold something, held something when last seen, or were
     * never seen: an empty one is recorded once, so its first project counts.
     *
     * @return Builder<Workspace>
     */
    private function workspacesToCheck(): Builder
    {
        return Workspace::query()->with('limitProfile')->where(static fn (Builder $query): Builder => $query
            ->whereDoesntHave('quotaStates')
            ->orWhereHas('quotaStates', static fn (Builder $states): Builder => $states->where('used', '>', 0))
            ->orWhereHas('projects')
            ->orWhereHas('databases')
            ->orWhereHas('buckets')
            ->orWhereHas('valkeys'));
    }

    /**
     * @param  list<QuotaGaugeData>  $gauges
     * @return array{bool, bool} Whether it was told in the app, and by email.
     */
    private function check(string $workspaceId, array $gauges): array
    {
        $workspace = Workspace::query()->whereKey($workspaceId)->lock(RowLock::NO_KEY_UPDATE)->first();

        if ($workspace === null) {
            return [false, false];
        }

        $now = CarbonImmutable::now();
        $states = WorkspaceQuotaState::query()->where('workspace_id', $workspace->id)->get()
            ->keyBy(static fn (WorkspaceQuotaState $state): string => $state->quota->value.$state->resource_id);
        $silent = $states->isEmpty() && $workspace->created_at?->lessThan($now->subHours(self::NEW_WORKSPACE_HOURS)) !== false;
        $current = [];
        $news = [];

        foreach ($gauges as $gauge) {
            $key = $gauge->quota->value.$gauge->resourceId;
            $state = $states->get($key) ?? new WorkspaceQuotaState([
                'workspace_id' => $workspace->id,
                'quota' => $gauge->quota,
                'resource_id' => (string) $gauge->resourceId,
            ]);
            $current[$key] = ['gauge' => $gauge, 'state' => $state];

            $this->policy->advance($state, $gauge, $silent);

            // One that eased since it was marked waits: it is not news now.
            if ($gauge->level() !== null && $this->policy->isDueInApp($state, $now)) {
                $state->fill(['app_pending' => false, 'notified_level' => $state->level, 'notified_at' => $now]);
                $news[] = $gauge;
            }

            if ($gauge->used !== null) {
                $state->save();
            }
        }

        // Of a bucket or store that is gone; one emailed about lately still holds the mail window.
        WorkspaceQuotaState::query()
            ->whereKey($states->diffKeys($current)
                ->reject(fn (WorkspaceQuotaState $state): bool => $state->emailed_at?->greaterThan($this->mailWindowStart($now)) === true)
                ->modelKeys())
            ->delete();

        if ($news !== []) {
            $this->tellInApp($workspace, $news);
        }

        return [$news !== [], $this->email($workspace, $current, $states, $now)];
    }

    /** @param  list<QuotaGaugeData>  $news */
    private function tellInApp(Workspace $workspace, array $news): void
    {
        $reached = array_filter($news, static fn (QuotaGaugeData $gauge): bool => $gauge->level() === QuotaLevel::Reached);

        foreach ($workspace->projectManagers() as $user) {
            $this->notifier->send(
                user: $user,
                category: NotificationCategory::Quota,
                title: $reached === [] ? 'Kuota workspace hampir habis' : 'Kuota workspace habis',
                message: sprintf(
                    'Pemakaian workspace %s: %s. %s%s',
                    $workspace->name,
                    implode(', ', array_map(static fn (QuotaGaugeData $gauge): string => $gauge->describe(), $news)),
                    count($news) === 1 ? $news[0]->quota->consequence() : 'Buka halaman workspace untuk melihat semua batasnya.',
                    $workspace->isClassSeat() ? ' Batas ruang peserta mengikuti kelasnya, jadi hubungi pengajar kalau butuh lebih.' : '',
                ),
                workspaceId: $workspace->id,
            );
        }
    }

    /**
     * @param  array<string, array{gauge: QuotaGaugeData, state: WorkspaceQuotaState}>  $current
     * @param  Collection<string, WorkspaceQuotaState>  $before
     */
    private function email(Workspace $workspace, array $current, Collection $before, CarbonImmutable $now): bool
    {
        $pending = array_filter($current, fn (array $entry): bool => $entry['gauge']->level() !== null && $this->policy->isDueByEmail($entry['state'], $now));

        if ($pending === []) {
            return false;
        }

        if ($before->contains(fn (WorkspaceQuotaState $state): bool => $state->emailed_at?->greaterThan($this->mailWindowStart($now)) === true)) {
            return false;
        }

        foreach ($pending as ['state' => $state]) {
            $state->update(['email_pending' => false, 'emailed_level' => $state->level, 'emailed_at' => $now]);
        }

        $this->notifier->emailOwners($workspace, NotificationCategory::Quota, new QuotaNoticeMailNotification(
            $workspace->id,
            $workspace->name,
            $workspace->isClassSeat(),
            array_values(array_map(static fn (array $entry): QuotaGaugeData => $entry['gauge'], $pending)),
        ));

        return true;
    }

    /** An email sent after this holds back the next one of the same workspace. */
    private function mailWindowStart(CarbonImmutable $now): CarbonImmutable
    {
        return $now->subMinutes(max(0, (int) config('sakala.notifications.email_coalesce_minutes')));
    }
}
