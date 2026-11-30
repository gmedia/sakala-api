<?php

declare(strict_types=1);

namespace App\Actions\Institution;

use App\Models\InstitutionDomain;
use App\Models\User;
use App\Support\Admin\AdminAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Names or blocks a host suffix for campus verification (ADR-025). A block
 * refuses new requests and confirmations for addresses at or under the
 * domain; claims already verified stay until they end or an admin revokes
 * them. Unblocking clears the reason.
 */
final class SaveInstitutionDomainAction
{
    /**
     * @param  array{name?: string|null, blocked?: bool, blocked_reason?: string|null}  $changes  Only the fields the admin sent.
     */
    public function handle(User $admin, ?InstitutionDomain $domain, string $hostSuffix, array $changes, string $reason): InstitutionDomain
    {
        return DB::transaction(function () use ($admin, $domain, $hostSuffix, $changes, $reason): InstitutionDomain {
            $record = $domain === null
                ? InstitutionDomain::query()->firstOrNew(['domain' => $hostSuffix])
                : InstitutionDomain::query()->whereKey($domain->id)->lockForUpdate()->firstOrFail();

            if (array_key_exists('name', $changes)) {
                $record->name = $changes['name'];
            }

            if (array_key_exists('blocked', $changes)) {
                $blocked = $changes['blocked'];
                $record->blocked_at = $blocked ? ($record->blocked_at ?? CarbonImmutable::now()) : null;
                $record->blocked_reason = $blocked ? ($changes['blocked_reason'] ?? $record->blocked_reason) : null;
            } elseif (array_key_exists('blocked_reason', $changes) && $record->blocked_at !== null) {
                $record->blocked_reason = $changes['blocked_reason'];
            }

            $created = ! $record->exists;
            $dirty = $record->getDirty();

            if ($created || $dirty !== []) {
                $record->save();

                AdminAudit::record($admin, $created ? 'institution_domain.created' : 'institution_domain.updated', $record, $reason, [
                    'domain' => $record->domain,
                    'name' => $record->name,
                    'blocked' => $record->blocked_at !== null,
                ]);
            }

            return $record;
        });
    }
}
