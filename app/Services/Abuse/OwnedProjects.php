<?php

declare(strict_types=1);

namespace App\Services\Abuse;

use App\Enums\WorkspaceRole;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkspaceMember;
use Illuminate\Database\Eloquent\Collection;

/** Every project in a workspace the account owns: its personal one, its class seats, and teams, also those with other owners. */
final class OwnedProjects
{
    /** @return Collection<int, Project> */
    public function of(User $owner): Collection
    {
        return Project::query()
            ->whereIn('workspace_id', WorkspaceMember::query()
                ->select('workspace_id')
                ->where('user_id', $owner->id)
                ->where('role', WorkspaceRole::Owner))
            ->with('workspace:id,name,type')
            ->orderBy('id')
            ->get();
    }
}
