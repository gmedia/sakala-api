<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\WorkspaceRole;
use App\Models\DatabaseExport;
use App\Models\ManagedDatabase;
use App\Models\User;

/**
 * Who may use the exports of a database: narrower than ManagedDatabasePolicy,
 * because one file carries everything the applications' own users stored.
 * Owners ask for them and take links; members only see that one exists;
 * viewers, class staff on a seat included, see nothing. There is no admin
 * bypass: an admin who does not own the workspace sees and deletes exports,
 * and never asks for one or takes a link. No request made with a personal
 * access token does anything.
 */
final class DatabaseExportPolicy
{
    public function before(User $user): ?bool
    {
        return $user->actsThroughAccessToken() ? false : null;
    }

    public function viewAny(User $user, ManagedDatabase $database): bool
    {
        return $user->isAdmin() || $this->roleOf($user, $database)?->managesProjects() === true;
    }

    public function create(User $user, ManagedDatabase $database): bool
    {
        return $this->isOwner($user, $database);
    }

    public function link(User $user, DatabaseExport $export, ManagedDatabase $database): bool
    {
        return $this->isOwner($user, $database);
    }

    public function delete(User $user, DatabaseExport $export, ManagedDatabase $database): bool
    {
        return $user->isAdmin() || $this->isOwner($user, $database);
    }

    private function isOwner(User $user, ManagedDatabase $database): bool
    {
        return $this->roleOf($user, $database) === WorkspaceRole::Owner;
    }

    private function roleOf(User $user, ManagedDatabase $database): ?WorkspaceRole
    {
        return $database->workspace?->authorizedRoleOf($user);
    }
}
