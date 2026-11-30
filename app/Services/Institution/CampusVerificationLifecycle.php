<?php

declare(strict_types=1);

namespace App\Services\Institution;

use App\Enums\DatabaseStatus;
use App\Enums\InstitutionVerificationStatus;
use App\Enums\NotificationCategory;
use App\Models\InstitutionVerification;
use App\Models\ManagedDatabase;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\Institution\CampusVerificationEndedNotification;
use App\Notifications\Institution\CampusVerificationGraceNotification;
use App\Notifications\Messages\SakalaMailMessage;
use App\Services\Notification\UserNotifier;
use App\Services\Runtime\PilotRuntimeLimitService;
use App\Support\Database\DatabaseSize;
use App\Support\Institution\CampusLimitsCopy;
use App\Support\Institution\CampusMail;
use App\Support\Institution\InstitutionAudit;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * The two transitions a verification takes towards its end (ADR-025), shared
 * by the user, the sweep, and admins. Callers run inside a transaction and
 * hold the claim's row lock.
 *
 * - startGrace(): `verified` to `grace`. The profile still applies and the
 *   address stays held for GRACE_DAYS.
 *
 * What the user is told depends on whether the campus profile sets the
 * personal workspace's limits: with an admin's profile there, the limits
 * neither carry on nor fall back. A revocation always carries the admin's
 * reason, in the email and in the app.
 * - end(): to `expired` or `revoked`. The campus profile is detached (only
 *   if a verification attached it), the address is cleared, and the database
 *   quota sweep locks the workspace's databases within a minute when they no
 *   longer fit (role NOLOGIN, backups still run). Nothing is deleted.
 */
final class CampusVerificationLifecycle
{
    public function __construct(
        private readonly CampusProfileGrant $grant,
        private readonly CampusVerificationPolicy $policy,
        private readonly PilotRuntimeLimitService $limits,
        private readonly UserNotifier $notifier,
    ) {}

    /** @param  bool  $released  The user released it, rather than it reaching `verified_until`. */
    public function startGrace(InstitutionVerification $claim, CarbonImmutable $from, bool $released, ?User $actor = null): void
    {
        if ($claim->status !== InstitutionVerificationStatus::Verified) {
            throw new LogicException('Only a verified claim enters grace.');
        }

        $graceEndsAt = $this->policy->graceEndsAt($from);
        $claim->forceFill(['status' => InstitutionVerificationStatus::Grace, 'grace_ends_at' => $graceEndsAt])->save();

        InstitutionAudit::record($actor, $released ? InstitutionAudit::RELEASED : InstitutionAudit::GRACE_STARTED, $claim, [
            'grace_ends_at' => $graceEndsAt->toAtomString(),
        ]);

        /** @var User $user */
        $user = $claim->user;
        // An admin's profile may set the workspace's limits: then the campus
        // limits never applied and nothing about them changes.
        $campusLimits = CampusProfileGrant::applies($this->grant->lockPersonalWorkspace($user));
        $until = SakalaMailMessage::wib($graceEndsAt);

        CampusMail::toUser($user, new CampusVerificationGraceNotification($graceEndsAt, $released, $campusLimits));
        $this->notifier->send(
            user: $user,
            category: NotificationCategory::Workspace,
            title: 'Verifikasi kampus berakhir',
            message: $campusLimits
                ? sprintf('Batas "Kampus terverifikasi" masih berlaku sampai %s. Setelah itu workspace pribadimu kembali memakai batas akun biasa. Verifikasi lagi kapan saja untuk memperpanjangnya.', $until)
                : sprintf('Email kampusmu tetap tercatat di akunmu sampai %s, lalu dilepas. %s Verifikasi lagi kapan saja untuk memperpanjangnya.', $until, CampusLimitsCopy::UNCHANGED),
            mandatory: true,
        );
    }

    public function end(InstitutionVerification $claim, InstitutionVerificationStatus $status, ?User $actor = null, ?string $reason = null): void
    {
        if (! in_array($status, [InstitutionVerificationStatus::Expired, InstitutionVerificationStatus::Revoked], true)) {
            throw new LogicException('A claim ends as expired or revoked.');
        }

        $wasActive = $claim->status->isActive();

        /** @var User $user */
        $user = $claim->user;
        $claim->forceFill([
            'status' => $status,
            'ended_at' => CarbonImmutable::now(),
            'email' => null,
            'canonical_email' => null,
            'code_hash' => null,
            'code_expires_at' => null,
            'revoked_reason' => $reason,
        ])->save();

        $released = false;
        $databasesLocked = false;

        if ($wasActive) {
            $workspace = $this->grant->lockPersonalWorkspace($user);
            $released = $this->grant->release($workspace);
            $databasesLocked = $released && $this->databasesWillLock($workspace);
        }

        InstitutionAudit::record($actor, $status === InstitutionVerificationStatus::Revoked ? InstitutionAudit::REVOKED : InstitutionAudit::EXPIRED, $claim, [
            'profile_released' => $released,
            ...($reason === null ? [] : ['reason' => $reason]),
        ]);

        if (! $wasActive) {
            return;
        }

        CampusMail::toUser($user, new CampusVerificationEndedNotification($released, $databasesLocked, $reason));
        $this->notifier->send(
            user: $user,
            category: NotificationCategory::Workspace,
            title: $this->endedTitle($status, $released, $databasesLocked),
            message: implode(' ', [
                ...($reason === null ? [] : [CampusLimitsCopy::revokedReason($reason)]),
                match (true) {
                    $databasesLocked => 'Database di workspace pribadimu dikunci karena tidak muat di batas akun biasa. Datanya tidak dihapus. Verifikasi email kampus lagi untuk membukanya.',
                    $released => 'Workspace pribadimu kembali memakai batas akun biasa. Verifikasi email kampus lagi kapan saja untuk memakai batas kampus.',
                    default => CampusLimitsCopy::UNCHANGED,
                },
            ]),
            mandatory: true,
        );
    }

    /** The in-app title: what ended, and what happened to the limits. */
    private function endedTitle(InstitutionVerificationStatus $status, bool $released, bool $databasesLocked): string
    {
        if ($status === InstitutionVerificationStatus::Revoked) {
            return $databasesLocked ? 'Verifikasi kampus dicabut, database dikunci' : 'Verifikasi kampus dicabut';
        }

        return match (true) {
            $databasesLocked => 'Batas kampus dilepas, database dikunci',
            $released => 'Batas kampus dilepas',
            default => 'Verifikasi kampus berakhir',
        };
    }

    /** Whether the database quota sweep will lock the workspace's databases under its limits now. */
    private function databasesWillLock(Workspace $workspace): bool
    {
        $hasDatabases = ManagedDatabase::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('status', DatabaseStatus::provisionedCases())
            ->exists();

        if (! $hasDatabases) {
            return false;
        }

        $limitMb = $this->limits->limitsFor($workspace->refresh())->max_database_storage_mb;

        return ManagedDatabase::storageBytesIn($workspace->id) >= DatabaseSize::bytesOf($limitMb);
    }
}
