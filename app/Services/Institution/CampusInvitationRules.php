<?php

declare(strict_types=1);

namespace App\Services\Institution;

use App\Enums\LegalDocument;
use App\Enums\ProjectStatus;
use App\Models\CampusInvitation;
use App\Models\InstitutionVerification;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may get the one campus invitation email, and from when (ADR-025). It
 * follows what the privacy notice says from privasi-v6: the account's own
 * login email is a verified address under `.ac.id`, the account has never
 * used campus verification, one email at most, and none after an objection.
 */
final class CampusInvitationRules
{
    /** privasi-v6, the first notice that names this email, is in force from here. */
    public const ALLOWED_FROM = '2027-01-05T00:00:00+07:00';

    private const FIRST_NOTICE = 6;

    /** The notice names `.ac.id` whatever else the installation accepts. */
    private const ADDRESS_SUFFIX = '.ac.id';

    public function __construct(
        private readonly CampusLoginEmailOffer $offer,
    ) {}

    public static function allowedFrom(): CarbonImmutable
    {
        return CarbonImmutable::parse(self::ALLOWED_FROM);
    }

    /**
     * Whether the privacy notice in force covers this email. The date alone
     * would not notice that privasi-v6 was postponed; a notice under another
     * name, of another installation, is that operator's to judge.
     */
    public static function coveredByNotice(): bool
    {
        if (now()->lt(self::allowedFrom())) {
            return false;
        }

        return preg_match('/^privasi-v(\d+)$/', LegalDocument::PrivacyNotice->currentVersion(), $match) !== 1
            || (int) $match[1] >= self::FIRST_NOTICE;
    }

    /**
     * Accounts no invitation row exists for and that may be eligible, a cheap
     * first cut of eligible().
     *
     * @return Builder<User>
     */
    public function candidates(): Builder
    {
        return User::query()
            ->whereNotNull('email_verified_at')
            ->whereRaw('LOWER(email) LIKE ?', ['%'.self::ADDRESS_SUFFIX])
            ->whereDoesntHave('institutionVerifications')
            ->whereDoesntHave('campusInvitation');
    }

    /** Everything about the account but its invitation row. Checked when queueing and again right before sending. */
    public function eligible(User $user): bool
    {
        if ($user->email_verified_at === null) {
            return false;
        }

        $match = $this->offer->match($user->email);

        return $match !== null
            && str_ends_with($match->host, self::ADDRESS_SUFFIX)
            && ! $this->offer->heldElsewhere($user, $match)
            && ! $this->everUsed($user)
            && ! $this->limitedOtherwise($user);
    }

    public static function optedOut(User $user): bool
    {
        return CampusInvitation::query()->whereKey($user->id)->whereNotNull('opted_out_at')->exists();
    }

    /**
     * Any claim counts, also a pending or an ended one. A code that was never
     * typed leaves no claim once the sweep deleted it, and then counts as
     * never used, as the notice says.
     */
    private function everUsed(User $user): bool
    {
        return InstitutionVerification::query()->where('user_id', $user->id)->exists();
    }

    /**
     * Under an admin's profile a verification changes nothing, and an account
     * whose own project is suspended is not one to offer more to. Accounts
     * themselves are never suspended, only their projects.
     */
    private function limitedOtherwise(User $user): bool
    {
        $workspace = Workspace::query()->where('personal_user_id', $user->id)->first(['id', 'limit_profile_id']);

        return $workspace !== null
            && ($workspace->limit_profile_id !== null
                || Project::query()->where('workspace_id', $workspace->id)->where('status', ProjectStatus::Suspended)->exists());
    }
}
