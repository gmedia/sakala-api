<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Workspace;
use App\Services\Database\DatabaseExportRules;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers 404 for database exports while they are off, or while the workspace
 * of the route is outside the pilot (SAKALA_DATABASE_EXPORTS_WORKSPACE_IDS).
 */
final class EnsureDatabaseExportsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        $workspace = $request->route('workspace');

        abort_unless($workspace instanceof Workspace && DatabaseExportRules::enabledFor($workspace->id), Response::HTTP_NOT_FOUND);

        return $next($request);
    }
}
