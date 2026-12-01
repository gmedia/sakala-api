<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

use App\Data\Learn\ProjectMoveShortfallData;

/**
 * The project, with what it runs and the database, bucket, and Valkey store
 * attached to it, does not fit the limits of the personal workspace (ADR-026,
 * slice A5). Nothing moved: a project never leaves part of itself behind in a
 * seat that will be deleted.
 */
final class ProjectMoveQuotaExceededException extends ClassroomRuleException
{
    public const CODE = 'PROJECT_MOVE_QUOTA_EXCEEDED';

    public const STATUS = 422;

    public const CONTEXT = ['resources' => 'project-move-shortfalls'];

    public const DESCRIPTION = 'The personal workspace has no room for the project and what moves with it. `resources` lists every limit that does not fit, each with `resource` (which limit), `limit` (the personal workspace\'s limit), `in_use` (what the personal workspace already uses), and `needed` (what the project brings); `in_use + needed > limit` for each. Nothing moved. Free room in the personal workspace, or ask an admin for a larger limit, then try again.';

    /** @param non-empty-list<ProjectMoveShortfallData> $shortfalls */
    public function __construct(public readonly array $shortfalls)
    {
        parent::__construct('Workspace pribadimu tidak punya cukup tempat untuk proyek ini: '.implode(', ', array_map(
            static fn (ProjectMoveShortfallData $shortfall): string => $shortfall->label(),
            $shortfalls,
        )).'. Belum ada yang dipindahkan.');
    }

    /** @return array{resources: list<array{resource: string, limit: int, in_use: int, needed: int}>} */
    public function context(): array
    {
        return ['resources' => array_map(static fn (ProjectMoveShortfallData $shortfall): array => $shortfall->toArray(), $this->shortfalls)];
    }
}
