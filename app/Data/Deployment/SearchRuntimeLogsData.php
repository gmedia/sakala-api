<?php

declare(strict_types=1);

namespace App\Data\Deployment;

use App\Enums\LogStream;

/** A runtime log search of one project (GET app/projects/{project}/runtime-logs). */
final readonly class SearchRuntimeLogsData
{
    public function __construct(
        public RuntimeLogWindowData $window,
        public int $perPage,
        /** Case-insensitive substring, taken literally; null means every line. */
        public ?string $query = null,
        /** `web` for the deployment's own lines, or a worker name. */
        public ?string $process = null,
        public ?LogStream $stream = null,
        public ?string $deploymentId = null,
        /** Whether lines of the uptime probe (RuntimeLogPolicy::PROBE_MARKER) are included. */
        public bool $includeProbes = false,
        public ?string $cursor = null,
    ) {}
}
