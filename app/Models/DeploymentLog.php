<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\LogStream;
use Database\Factories\DeploymentLogFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $sequence Monotonic per deployment, from 1.
 * @property LogStream $stream
 * @property string|null $process The worker name or `job` the line came from (ADR-022); null for build, release, and web lines.
 * @property Carbon $recorded_at
 * @property string|null $project_id The deployment's project, for runtime log search; null on lines stored before it.
 * @property bool $runtime Whether the line is what a running container printed (RuntimeLogPolicy::isRuntimeLine()).
 */
#[Fillable([
    'deployment_id',
    'project_id',
    'agent_command_id',
    'sequence',
    'stream',
    'process',
    'message',
    'recorded_at',
    'idempotency_key',
    'payload_hash',
    'runtime',
])]

class DeploymentLog extends Model
{
    /** @use HasFactory<DeploymentLogFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /** @return BelongsTo<Deployment, $this> */
    public function deployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class);
    }

    /** @return BelongsTo<AgentCommand, $this> */
    public function agentCommand(): BelongsTo
    {
        return $this->belongsTo(AgentCommand::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'stream' => LogStream::class,
            'recorded_at' => 'datetime',
            'runtime' => 'boolean',
        ];
    }
}
