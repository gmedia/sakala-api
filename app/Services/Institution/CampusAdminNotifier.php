<?php

declare(strict_types=1);

namespace App\Services\Institution;

use App\Enums\InstitutionVerificationStatus;
use App\Enums\NotificationCategory;
use App\Enums\UserRole;
use App\Models\InstitutionVerification;
use App\Models\User;
use App\Services\Notification\UserNotifier;
use Carbon\CarbonImmutable;

/**
 * Tells admins, in the app, when campus verification needs a look
 * (ADR-025): the active claims reached 80 % of the limit, or one institution
 * got 10 new verifications within 24 hours (an open email registration, for
 * example). Each fires once, at the moment the count reaches the threshold.
 */
final class CampusAdminNotifier
{
    public function __construct(
        private readonly CampusVerificationPolicy $policy,
        private readonly UserNotifier $notifier,
    ) {}

    /** Called after a new (not renewed) verification, inside its transaction. */
    public function afterNewVerification(int $activeNow, string $institutionDomain): void
    {
        $max = $this->policy->maxActive();

        if ($max > 0 && $activeNow === $this->policy->capacityWarningAt()) {
            $this->tellAdmins(
                'Kuota verifikasi kampus hampir penuh',
                sprintf('%d dari %d tempat verifikasi kampus sudah terpakai. Naikkan SAKALA_CAMPUS_VERIFICATION_MAX_ACTIVE setelah memeriksa koneksi dan disk database, atau biarkan permintaan baru ditolak saat penuh.', $activeNow, $max),
            );
        }

        $recent = InstitutionVerification::query()
            ->where('institution_domain', $institutionDomain)
            ->where('status', InstitutionVerificationStatus::Verified)
            ->where('verified_at', '>=', CarbonImmutable::now()->subHours(CampusVerificationPolicy::SPIKE_WINDOW_HOURS))
            ->count();

        if ($recent === CampusVerificationPolicy::INSTITUTION_SPIKE_COUNT) {
            $this->tellAdmins(
                'Lonjakan verifikasi kampus',
                sprintf('%s mendapat %d verifikasi kampus baru dalam %d jam terakhir. Periksa apakah domain ini membuka pendaftaran email untuk umum, dan blokir kalau perlu.', $institutionDomain, $recent, CampusVerificationPolicy::SPIKE_WINDOW_HOURS),
            );
        }
    }

    private function tellAdmins(string $title, string $message): void
    {
        User::query()->where('role', UserRole::Admin)->orderBy('id')->each(function (User $admin) use ($title, $message): void {
            $this->notifier->send($admin, NotificationCategory::Workspace, $title, $message, mandatory: true);
        });
    }
}
