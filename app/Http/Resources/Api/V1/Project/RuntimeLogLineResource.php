<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Project;

use App\Models\DeploymentLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DeploymentLog
 */
final class RuntimeLogLineResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** @var int */
            'id' => $this->id,
            'deployment_id' => $this->deployment_id,
            /**
             * The deployment's number within the project, as in its history.
             *
             * @var int
             */
            'deployment_sequence' => $this->deployment->sequence,
            /**
             * The line's position in its deployment's log, for `#L{sequence}` links.
             *
             * @var int
             */
            'sequence' => $this->sequence,
            'stream' => $this->stream,
            /** The worker the line came from; `null` for the web process. */
            'process' => $this->process,
            'message' => $this->message,
            // The column is NOT NULL; Carbon only declares toISOString() as nullable.
            /** @var string */
            'recorded_at' => $this->recorded_at->toISOString(),
        ];
    }
}
