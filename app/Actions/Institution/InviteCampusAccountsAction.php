<?php

declare(strict_types=1);

namespace App\Actions\Institution;

use App\Data\Institution\CampusInvitationResult;
use App\Models\CampusInvitation;
use App\Models\InstitutionVerification;
use App\Models\User;
use App\Notifications\Institution\CampusInvitationNotification;
use App\Services\Institution\CampusInvitationRules;
use App\Services\Institution\CampusLoginEmailOffer;
use App\Services\Institution\CampusVerificationPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Queues the campus invitation to every eligible account that never had it
 * (CampusInvitationRules). The account's row is committed before its email is
 * queued, and the email claims `sent_at` right before it goes out, so a
 * crash, a repeated run, two runs at once, or a retried job can lose an email
 * but never send it twice. Stops when no verification
 * can be started any more, such as when the total limit is reached.
 */
final class InviteCampusAccountsAction
{
    private const CHUNK = 200;

    public function __construct(
        private readonly CampusInvitationRules $rules,
        private readonly CampusLoginEmailOffer $offer,
        private readonly CampusVerificationPolicy $policy,
    ) {}

    public function handle(bool $dryRun = false, ?int $limit = null, int $intervalSeconds = 1): CampusInvitationResult
    {
        $alreadyInvited = CampusInvitation::query()->whereNotNull('sent_at')->count();
        $notSentYet = CampusInvitation::query()->whereNotNull('queued_at')->whereNull('sent_at')->whereNull('opted_out_at')->count();
        $waiting = 0;
        $queued = 0;
        $open = ! $dryRun;
        $start = CarbonImmutable::now();

        foreach ($this->rules->candidates()->lazyById(self::CHUNK) as $user) {
            if (! $this->rules->eligible($user)) {
                continue;
            }

            $waiting++;

            if (! $open || ($limit !== null && $queued >= $limit)) {
                continue;
            }

            $offer = $this->offer->current();

            if ($offer === null) {
                $open = false;

                continue;
            }

            $sendAt = $start->addSeconds($queued * $intervalSeconds);

            if (CampusInvitation::query()->insertOrIgnore(['user_id' => $user->id, 'queued_at' => now()]) === 1) {
                $user->notify((new CampusInvitationNotification($offer))->delay($sendAt));
                $queued++;
            }
        }

        return new CampusInvitationResult(
            waiting: $waiting,
            queued: $queued,
            alreadyInvited: $alreadyInvited,
            notSentYet: $notSentYet,
            optedOut: CampusInvitation::query()->whereNotNull('opted_out_at')->count(),
            placesLeft: max(0, $this->policy->maxActive() - InstitutionVerification::query()->active()->count()),
        );
    }

    /**
     * Records that the account objected. An email still waiting in the queue
     * is then held back. Returns when the invitation went out, or null.
     */
    public function leaveOut(User $user): ?CarbonImmutable
    {
        // One statement: a worker holding an email back may delete the row at any moment before it. The first objection keeps its time.
        CampusInvitation::query()->upsert(
            [['user_id' => $user->id, 'opted_out_at' => now()]],
            ['user_id'],
            ['opted_out_at' => DB::raw('COALESCE(campus_invitations.opted_out_at, excluded.opted_out_at)')],
        );

        return CampusInvitation::query()->whereKey($user->id)->sole()->sent_at;
    }
}
