<?php

declare(strict_types=1);

namespace App\Exceptions\Workspace;

use Symfony\Component\HttpFoundation\Response;

/**
 * A class seat (ADR-026) cannot be renamed, deleted, left, or given members
 * through the workspace endpoints: its members change only through the class.
 */
final class WorkspaceManagedByClassroomException extends WorkspaceRuleException
{
    public function __construct()
    {
        parent::__construct('Ruang peserta diatur oleh kelasnya. Anggota, nama, dan keberadaannya hanya berubah lewat kelas.');
    }

    public function errorCode(): string
    {
        return 'WORKSPACE_MANAGED_BY_CLASSROOM';
    }

    public function status(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
