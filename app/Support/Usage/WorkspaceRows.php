<?php

declare(strict_types=1);

namespace App\Support\Usage;

use App\Models\Workspace;
use App\Support\Database\RowLock;

/** What usage writers share about the workspaces their rows belong to. */
final class WorkspaceRows
{
    /** Rows per insert, to keep statements small. */
    public const BATCH_SIZE = 500;

    /**
     * Of `$ids`, the workspaces that still exist, kept from being deleted
     * until the transaction ends. The lock a foreign key check takes anyway,
     * taken first and in ID order: rows of a workspace deleted meanwhile are
     * left out instead of failing the insert. It does not block deployments.
     *
     * @param  array<int, string>  $ids
     * @return array<string, true>
     */
    public static function lockExisting(array $ids): array
    {
        $existing = [];

        foreach (array_chunk(self::sorted($ids), self::BATCH_SIZE) as $chunk) {
            foreach (Workspace::query()->whereKey($chunk)->orderBy('id')->lock(RowLock::KEY_SHARE)->pluck('id') as $id) {
                $existing[(string) $id] = true;
            }
        }

        return $existing;
    }

    /**
     * @param  array<int, string>  $ids
     * @return list<string>
     */
    private static function sorted(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }
}
