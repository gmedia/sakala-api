<?php

declare(strict_types=1);

namespace App\Exceptions\TwoFactor;

use App\Enums\TwoFactorRequirement;
use App\Models\Workspace;
use Illuminate\Support\Collection;

/** An account that must have a second factor (TwoFactorPolicy::requirementsOf()) cannot turn it off. */
final class TwoFactorDisableRefusedException extends TwoFactorRuleException
{
    public const CODE = 'TWO_FACTOR_DISABLE_REFUSED';

    public const STATUS = 409;

    public const CONTEXT = ['required_by' => 'string-list', 'workspaces' => 'workspace-list'];

    public const DESCRIPTION = 'Two-factor authentication is required for this account, so it cannot be turned off. `required_by` lists why (`admin_role`, `team_owner`), and `workspaces` the teams it owns that require it.';

    /**
     * @param  non-empty-list<TwoFactorRequirement>  $requirements
     * @param  Collection<int, Workspace>  $teams  the owned teams behind TeamOwner
     */
    public function __construct(
        private readonly array $requirements,
        private readonly Collection $teams,
    ) {
        parent::__construct(in_array(TwoFactorRequirement::AdminRole, $requirements, true)
            ? 'Akun admin wajib memakai verifikasi dua langkah, jadi tidak bisa dimatikan.'
            : "Kamu pemilik tim yang mewajibkan verifikasi dua langkah ({$teams->pluck('name')->implode(', ')}), jadi tidak bisa dimatikan. Matikan dulu kewajibannya di pengaturan tim itu.");
    }

    /** @return array{required_by: list<string>, workspaces: list<array{id: string, name: string, slug: string}>} */
    public function context(): array
    {
        return [
            'required_by' => array_map(static fn (TwoFactorRequirement $requirement): string => $requirement->value, $this->requirements),
            'workspaces' => array_values($this->teams
                ->map(static fn (Workspace $team): array => ['id' => $team->id, 'name' => $team->name, 'slug' => $team->slug])
                ->all()),
        ];
    }
}
