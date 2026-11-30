<?php

declare(strict_types=1);

namespace App\Services\Institution;

use App\Enums\NotificationCategory;
use App\Enums\UserRole;
use App\Models\InstitutionVerification;
use App\Models\User;
use App\Services\Notification\UserNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Tells admins, in the app, when campus verification needs a look (ADR-025):
 *
 * - active claims at or above 80 % of the limit;
 * - one institution with 10 or more new verifications (renewals and changes
 *   of address left out) within 24 hours, for example an open email
 *   registration;
 * - a shared code email limit (per institution or in total) reached, so a
 *   mass blocking is visible.
 *
 * Each notice goes out at most once per window: a cache marker added with
 * Cache::add(), which only one caller can create, is the "already told" flag.
 */
final class CampusAdminNotifier
{
    private const MARKER_PREFIX = 'campus-admin-notice:';

    private const SECONDS_PER_HOUR = 3600;

    public function __construct(
        private readonly CampusVerificationPolicy $policy,
        private readonly UserNotifier $notifier,
    ) {}

    /** Called after a new (not renewed) verification, inside its transaction. */
    public function afterNewVerification(int $activeNow, string $institutionDomain): void
    {
        $max = $this->policy->maxActive();
        $window = CampusVerificationPolicy::SPIKE_WINDOW_HOURS * self::SECONDS_PER_HOUR;

        if ($max > 0 && $activeNow >= $this->policy->capacityWarningAt() && $this->firstInWindow('capacity', $window)) {
            $this->tellAdmins(
                'Kuota verifikasi kampus hampir penuh',
                sprintf('%d dari %d tempat verifikasi kampus sudah terpakai. Naikkan SAKALA_CAMPUS_VERIFICATION_MAX_ACTIVE setelah memeriksa koneksi dan disk database, atau biarkan permintaan baru ditolak saat penuh.', $activeNow, $max),
            );
        }

        $recent = InstitutionVerification::query()
            ->where('institution_domain', $institutionDomain)
            ->where('is_renewal', false)
            ->where('verified_at', '>=', CarbonImmutable::now()->subHours(CampusVerificationPolicy::SPIKE_WINDOW_HOURS))
            ->count();

        if ($recent >= CampusVerificationPolicy::INSTITUTION_SPIKE_COUNT && $this->firstInWindow('spike:'.$institutionDomain, $window)) {
            $this->tellAdmins(
                'Lonjakan verifikasi kampus',
                sprintf('%s mendapat %d verifikasi kampus baru dalam %d jam terakhir. Periksa apakah domain ini membuka pendaftaran email untuk umum, dan blokir kalau perlu.', $institutionDomain, $recent, CampusVerificationPolicy::SPIKE_WINDOW_HOURS),
            );
        }
    }

    /**
     * A shared code email limit refused a request.
     *
     * @param  'institution'|'total'  $scope
     */
    public function codeLimitReached(string $scope, ?string $institutionDomain, int $limit, int $windowSeconds): void
    {
        if (! $this->firstInWindow('code-limit:'.$scope.':'.($institutionDomain ?? 'all'), $windowSeconds)) {
            return;
        }

        $hours = max(1, intdiv($windowSeconds, self::SECONDS_PER_HOUR));

        $this->tellAdmins(
            'Batas email kode kampus tercapai',
            $scope === 'institution'
                ? sprintf('%s sudah memakai %d email kode verifikasi dalam %d jam, jadi permintaan berikutnya dari kampus itu ditolak sampai jendelanya lewat. Kalau ini penyalahgunaan, blokir domainnya atau cabut klaim yang mencurigakan.', $institutionDomain, $limit, $hours)
                : sprintf('Seluruh instalasi sudah mengirim %d email kode verifikasi kampus dalam %d jam, jadi permintaan baru ditolak sampai jendelanya lewat. Periksa daftar klaim untuk mencari penyalahgunaan.', $limit, $hours),
        );
    }

    private function firstInWindow(string $marker, int $seconds): bool
    {
        return Cache::add(self::MARKER_PREFIX.$marker, true, $seconds);
    }

    private function tellAdmins(string $title, string $message): void
    {
        User::query()->where('role', UserRole::Admin)->orderBy('id')->each(function (User $admin) use ($title, $message): void {
            $this->notifier->send($admin, NotificationCategory::Workspace, $title, $message, mandatory: true);
        });
    }
}
