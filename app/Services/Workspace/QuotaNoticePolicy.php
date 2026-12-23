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
     * Moves the state to what is used now and marks what has to be told.
     * `$silent` records without telling: the first look at a workspace that
     * was there before. A use nobody knows changes nothing.
     *
     * @return bool Whether to tell in the app; an email is marked on the state.
     */
    public function advance(WorkspaceQuotaState $state, QuotaGaugeData $gauge, CarbonImmutable $now, bool $silent): bool
    {
        if ($gauge->used === null) {
            return false;
        }

        $before = $state->level;
        $limitChanged = $state->exists && $state->quota_limit !== $gauge->limit;
        // Someone changed the limit under a use that was already this high.
        $byLimit = $limitChanged && QuotaLevel::rank(QuotaLevel::of($state->used, $gauge->limit)) >= QuotaLevel::rank($gauge->level());
        $level = $this->levelAfter($before, $gauge, $limitChanged);
        $crossed = QuotaLevel::rank($level) > QuotaLevel::rank($before);

        $state->fill(['used' => $gauge->used, 'quota_limit' => $gauge->limit, 'level' => $level]);

        if ($limitChanged) {
            $state->fill(['notified_level' => null, 'notified_at' => null]);
        }

        if (QuotaLevel::rank($level) < QuotaLevel::rank($before)) {
            $state->email_pending = false;
        }

        if (! $crossed || $silent || ! $this->isNews($gauge) || $this->toldRecently($state, $level, $now)) {
            return false;
        }

        $inApp = $gauge->quota->isNoticedInApp();
        $email = ! $byLimit && $this->isEmailed($gauge);

        if ($inApp || $email) {
            $state->fill(['notified_level' => $level, 'notified_at' => $now]);
        }

        if ($email) {
            $state->email_pending = true;
        }

        return $inApp;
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

    private function toldRecently(WorkspaceQuotaState $state, ?QuotaLevel $level, CarbonImmutable $now): bool
    {
        return $state->notified_at !== null
            && $state->notified_at->greaterThan($now->subDays(self::REPEAT_AFTER_DAYS))
            && QuotaLevel::rank($state->notified_level) >= QuotaLevel::rank($level);
    }
}
