<?php

declare(strict_types=1);

namespace App\Exceptions\TwoFactor;

use App\Models\Workspace;

/**
 * A member without a second factor used a team that requires one, or a class
 * seat they reach as staff of such a team. Only ever told to a member:
 * everyone else keeps the generic 403 (Workspace::authorizedRoleOf()).
 */
final class WorkspaceTwoFactorRequiredException extends TwoFactorRuleException
{
    public const CODE = 'WORKSPACE_TWO_FACTOR_REQUIRED';

    public const STATUS = 403;

    public const CONTEXT = ['workspace_id' => 'string', 'workspace_name' => 'string'];

    public const DESCRIPTION = 'The workspace requires two-factor authentication and this account has not turned it on. Turning it on opens the workspace at once.';

    public function __construct(private readonly Workspace $workspace)
    {
        parent::__construct("{$workspace->name} mewajibkan verifikasi dua langkah. Aktifkan dulu di pengaturan akun, lalu coba lagi.");
    }

    /** @return array{workspace_id: string, workspace_name: string} */
    public function context(): array
    {
        return ['workspace_id' => $this->workspace->id, 'workspace_name' => $this->workspace->name];
    }
}
