<?php

declare(strict_types=1);

namespace App\Actions\Institution;

use App\Enums\InstitutionVerificationStatus;
use App\Models\InstitutionVerification;
use App\Models\User;
use App\Services\Institution\CampusVerificationLifecycle;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * "Lepas verifikasi" (ADR-025, decision 8): a verified claim enters its
 * 30-day grace at once, the same as reaching its end, and the address stays
 * held meanwhile so one email cannot be moved between accounts to multiply
 * quota. A pending claim is discarded with its address. Releasing again
 * changes nothing.
 */
final class ReleaseCampusVerificationAction
{
    public function __construct(
        private readonly CampusVerificationLifecycle $lifecycle,
    ) {}

    public function handle(User $user): void
    {
        DB::transaction(function () use ($user): void {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            InstitutionVerification::query()
                ->where('user_id', $user->id)
                ->where('status', InstitutionVerificationStatus::Pending)
                ->delete();

            /** @var InstitutionVerification|null $claim */
            $claim = InstitutionVerification::query()
                ->where('user_id', $user->id)
                ->where('status', InstitutionVerificationStatus::Verified)
                ->lockForUpdate()
                ->first();

            if ($claim !== null) {
                $this->lifecycle->startGrace($claim, CarbonImmutable::now(), released: true, actor: $user);
            }
        });
    }
}
