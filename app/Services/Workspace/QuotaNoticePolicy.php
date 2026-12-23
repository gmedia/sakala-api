<?php

declare(strict_types=1);

namespace App\Services\Workspace;

use App\Data\Workspace\QuotaGaugeData;
use App\Enums\QuotaLevel;
use App\Models\WorkspaceQuotaState;
use Carbon\CarbonImmutable;

/**
 * When a quota's use is news, and by which channel
 * (docs/API_CONVENTIONS.md, Pemberitahuan kuota). Decides only; it reads and
 * writes nothing.
 */
final class QuotaNoticePolicy
{
    /** A second crossing to a level already told is not news again this soon: containers sleep and wake all day. */
    public const REPEAT_AFTER_DAYS = 7;

    /** Smallest count limit that is emailed about. Using all of a smaller one is ordinary use. */
    public const MIN_EMAILED_COUNT_LIMIT = 5;

    /** Smallest count limit worth a notice: the only way to use a limit of one is to fill it. */
    private const MIN_NOTICED_COUNT_LIMIT = 2;

    public static function enabled(): bool
    {
        return config('sakala.quota_notices.enabled') === true;
    }

    /**
     * Moves the state to what is used now and marks a crossing as still to be
     * told, per channel. `$silent` records without marking: the first look at
     * a workspace that was there before. A use nobody knows changes nothing.
     */
    public function advance(WorkspaceQuotaState $state, QuotaGaugeData $gauge, bool $silent): void
    {
        if ($gauge->used === null) {
            return;
        }

        $before = $state->level;
        $limitChanged = $state->exists && $state->quota_limit !== $gauge->limit;
        // Someone changed the limit under a use that was already this high.
        $byLimit = $limitChanged && QuotaLevel::rank(QuotaLevel::of($state->used, $gauge->limit)) >= QuotaLevel::rank($gauge->level());
        $level = $this->levelAfter($before, $gauge, $limitChanged);

        $state->fill(['used' => $gauge->used, 'quota_limit' => $gauge->limit, 'level' => $level]);

        if ($limitChanged) {
            // What was told was about another limit.
            $state->fill(['notified_level' => null, 'emailed_level' => null]);
        }

        if (QuotaLevel::rank($level) < QuotaLevel::rank($before)) {
            $state->fill(['app_pending' => false, 'email_pending' => false]);
        }

        if ($level === null || QuotaLevel::rank($level) <= QuotaLevel::rank($before) || $silent || ! $this->isNews($gauge)) {
            return;
        }

        if ($gauge->quota->isNoticedInApp($level)) {
            $state->app_pending = true;
        }

        if (! $byLimit && $this->isEmailed($gauge)) {
            $state->email_pending = true;
        }
    }

    /**
     * Whether to tell the pending crossing in the app now. One told lately
     * waits, and so does one whose use eased meanwhile: a notice says what is
     * so now, and is told if use is that high again.
     */
    public function isDueInApp(WorkspaceQuotaState $state, QuotaGaugeData $gauge, CarbonImmutable $now): bool
    {
        return $state->app_pending && $gauge->level() === $state->level && ! $this->isRecent($state->notified_level, $state->notified_at, $state->level, $now);
    }

    /** The same for email. */
    public function isDueByEmail(WorkspaceQuotaState $state, QuotaGaugeData $gauge, CarbonImmutable $now): bool
    {
        return $state->email_pending && $gauge->level() === $state->level && ! $this->isRecent($state->emailed_level, $state->emailed_at, $state->level, $now);
    }

    /**
     * Within one crossing the level only rises. It ends when use falls below
     * QuotaLevel::CLEAR_PERCENT, or when the limit itself changes.
     */
    private function levelAfter(?QuotaLevel $before, QuotaGaugeData $gauge, bool $limitChanged): ?QuotaLevel
    {
        $now = $gauge->level();

        if ($limitChanged || $gauge->used === null || $gauge->limit === null) {
            return $now;
        }

        if (! QuotaLevel::isAtLeast($gauge->used, $gauge->limit, QuotaLevel::CLEAR_PERCENT) || $gauge->used === 0) {
            return null;
        }

        return QuotaLevel::rank($now) > QuotaLevel::rank($before) ? $now : $before;
    }

    private function isNews(QuotaGaugeData $gauge): bool
    {
        if (! $gauge->quota->isNoticed() || $gauge->fillsByDesign) {
            return false;
        }

        return $gauge->quota->isBytes()
            || $gauge->limit === null
            || $gauge->limit >= self::MIN_NOTICED_COUNT_LIMIT
            || $gauge->used > $gauge->limit;
    }

    private function isEmailed(QuotaGaugeData $gauge): bool
    {
        return $gauge->quota->isBytes() || $gauge->limit >= self::MIN_EMAILED_COUNT_LIMIT;
    }

    /** Whether this level, or a worse one, was told less than REPEAT_AFTER_DAYS ago. */
    private function isRecent(?QuotaLevel $told, ?CarbonImmutable $at, ?QuotaLevel $level, CarbonImmutable $now): bool
    {
        return $at !== null
            && $at->greaterThan($now->subDays(self::REPEAT_AFTER_DAYS))
            && QuotaLevel::rank($told) >= QuotaLevel::rank($level);
    }
}
