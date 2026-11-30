<?php

declare(strict_types=1);

namespace App\Actions\Institution;

use App\Data\Institution\CampusVerificationSweepData;
use App\Enums\InstitutionVerificationStatus;
use App\Models\InstitutionVerification;
use App\Models\User;
use App\Notifications\Institution\CampusVerificationReminderNotification;
use App\Services\Institution\CampusVerificationLifecycle;
use App\Services\Institution\CampusVerificationPolicy;
use App\Support\Institution\CampusMail;
use App\Support\Institution\InstitutionAudit;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The timeline of campus verifications (ADR-025), safe to run again at any
 * time: every step re-reads the claim under its row lock and records what it
 * did on the claim, so a second run, or two at once, does nothing twice.
 *
 * 1. Reminders 30 and 7 days before `verified_until`, to the account email
 *    and the campus address. A claim already past both thresholds gets one.
 * 2. `verified` past `verified_until` enters `grace` until 30 days after it.
 * 3. `grace` past `grace_ends_at` becomes `expired`: profile detached,
 *    address cleared, databases locked by the quota sweep when they no
 *    longer fit. Nothing is deleted.
 * 4. Housekeeping: pending claims whose code expired a day ago are deleted
 *    with their address, and code hashes of confirmed claims are cleared once
 *    the code would have expired.
 *
 * Does nothing while SAKALA_CAMPUS_VERIFICATION_ENABLED is off: profiles stay
 * attached and the timeline waits.
 */
final class SweepCampusVerificationsAction
{
    public function __construct(
        private readonly CampusVerificationLifecycle $lifecycle,
        private readonly CampusVerificationPolicy $policy,
    ) {}

    public function handle(): CampusVerificationSweepData
    {
        $sweep = new CampusVerificationSweepData;

        if (! CampusVerificationPolicy::enabled()) {
            return $sweep;
        }

        $now = CarbonImmutable::now();

        $this->each(
            InstitutionVerification::query()
                ->where('status', InstitutionVerificationStatus::Verified)
                ->where('verified_until', '>', $now)
                ->where('verified_until', '<=', $now->addDays(CampusVerificationPolicy::FIRST_REMINDER_DAYS))
                ->where(fn ($query) => $query->whereNull('reminded_30_days_at')->orWhere(fn ($query) => $query
                    ->whereNull('reminded_7_days_at')
                    ->where('verified_until', '<=', $now->addDays(CampusVerificationPolicy::LAST_REMINDER_DAYS)))),
            function (InstitutionVerification $claim) use ($now, $sweep): void {
                if ($this->remind($claim, $now)) {
                    $sweep->reminded++;
                }
            },
        );

        $this->each(
            InstitutionVerification::query()
                ->where('status', InstitutionVerificationStatus::Verified)
                ->where('verified_until', '<=', $now),
            function (InstitutionVerification $claim) use ($now, $sweep): void {
                if ($claim->status === InstitutionVerificationStatus::Verified && $claim->verified_until?->lessThanOrEqualTo($now)) {
                    $this->lifecycle->startGrace($claim, $claim->verified_until, released: false);
                    $sweep->graceStarted++;
                }
            },
        );

        $this->each(
            InstitutionVerification::query()
                ->where('status', InstitutionVerificationStatus::Grace)
                ->where('grace_ends_at', '<=', $now),
            function (InstitutionVerification $claim) use ($now, $sweep): void {
                if ($claim->status === InstitutionVerificationStatus::Grace && $claim->grace_ends_at?->lessThanOrEqualTo($now)) {
                    $this->lifecycle->end($claim, InstitutionVerificationStatus::Expired);
                    $sweep->expired++;
                }
            },
        );

        $sweep->pendingDeleted = InstitutionVerification::query()
            ->where('status', InstitutionVerificationStatus::Pending)
            ->where('code_expires_at', '<', $now->subHours(CampusVerificationPolicy::PENDING_RETENTION_HOURS))
            ->delete();

        $sweep->codesCleared = InstitutionVerification::query()
            ->where('status', '!=', InstitutionVerificationStatus::Pending)
            ->whereNotNull('code_hash')
            ->where('code_expires_at', '<=', $now)
            ->update(['code_hash' => null]);

        return $sweep;
    }

    /**
     * Runs $step on each claim the query finds, one transaction per claim,
     * with the account and then the claim row locked (the order every campus
     * verification write takes) and the claim read again.
     *
     * @param  Builder<InstitutionVerification>  $query
     * @param  Closure(InstitutionVerification): void  $step
     */
    private function each($query, Closure $step): void
    {
        foreach ($query->orderBy('id')->get(['id', 'user_id']) as $found) {
            DB::transaction(function () use ($found, $step): void {
                User::query()->whereKey($found->user_id)->lockForUpdate()->first();
                $claim = InstitutionVerification::query()->whereKey($found->id)->lockForUpdate()->first();

                if ($claim !== null) {
                    $step($claim);
                }
            });
        }
    }

    private function remind(InstitutionVerification $claim, CarbonImmutable $now): bool
    {
        if ($claim->status !== InstitutionVerificationStatus::Verified || $claim->verified_until === null || $claim->verified_until->lessThanOrEqualTo($now)) {
            return false;
        }

        $last = $claim->verified_until->lessThanOrEqualTo($now->addDays(CampusVerificationPolicy::LAST_REMINDER_DAYS));
        $first = $claim->verified_until->lessThanOrEqualTo($now->addDays(CampusVerificationPolicy::FIRST_REMINDER_DAYS));

        if ($last && $claim->reminded_7_days_at === null) {
            $claim->forceFill(['reminded_7_days_at' => $now, 'reminded_30_days_at' => $claim->reminded_30_days_at ?? $now])->save();
            $days = CampusVerificationPolicy::LAST_REMINDER_DAYS;
        } elseif ($first && $claim->reminded_30_days_at === null) {
            $claim->forceFill(['reminded_30_days_at' => $now])->save();
            $days = CampusVerificationPolicy::FIRST_REMINDER_DAYS;
        } else {
            return false;
        }

        InstitutionAudit::record(null, InstitutionAudit::REMINDED, $claim, ['days_before' => $days]);

        $notification = new CampusVerificationReminderNotification($claim->verified_until, $this->policy->graceEndsAt($claim->verified_until));
        /** @var User $user */
        $user = $claim->user;
        CampusMail::toUser($user, $notification);

        if ($claim->email !== null && strcasecmp($claim->email, $user->email) !== 0) {
            CampusMail::toAddress($claim->email, $notification);
        }

        return true;
    }
}
