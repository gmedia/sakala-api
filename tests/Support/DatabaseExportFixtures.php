<?php

declare(strict_types=1);

use App\Enums\AgentCommandType;
use App\Enums\UserRole;
use App\Models\AgentCommand;
use App\Models\AgentNode;
use App\Models\DatabaseExport;
use App\Models\ManagedDatabase;
use App\Models\User;
use App\Services\Auth\RecentAuthentication;
use App\Services\Database\DatabaseExportStorage;
use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

const EXPORT_ENDPOINT = 'https://s3.export.test';

/** The export bucket in memory. The real disk and SDK sign and build requests; only the network is replaced. */
final class FakeExportBucket
{
    /** @var array<string, true> */
    public array $keys = [];

    /** @var list<string> objects the bucket no longer has although the API thinks so */
    public array $lost = [];

    public bool $down = false;

    /** @var list<string> names of the S3 operations that ran */
    public array $operations = [];

    public function __invoke(CommandInterface $command): PromiseInterface
    {
        $this->operations[] = $command->getName();

        if ($this->down) {
            return Create::rejectionFor(['exception' => new RuntimeException('connection refused'), 'response' => null]);
        }

        if ($command['Bucket'] !== DatabaseExportStorage::BUCKET) {
            return Create::rejectionFor(new LogicException('Another bucket.'));
        }

        return match ($command->getName()) {
            'ListObjectsV2' => Create::promiseFor(new Result([
                'IsTruncated' => false,
                'Contents' => array_map(static fn (string $key): array => ['Key' => $key, 'Size' => 1, 'LastModified' => now()->toDateTime()], array_keys($this->keys)),
            ])),
            'HeadObject' => in_array($command['Key'], $this->lost, true)
                ? Create::rejectionFor(new S3Exception('Not found', $command, ['response' => new Response(404)]))
                : Create::promiseFor(new Result([])),
            'DeleteObject' => $this->remove((string) $command['Key']),
            default => Create::rejectionFor(new LogicException('Unexpected '.$command->getName())),
        };
    }

    private function remove(string $key): PromiseInterface
    {
        unset($this->keys[$key]);

        return Create::promiseFor(new Result([]));
    }
}

/** Turns exports on with everything they need, and returns the bucket. */
function enableDatabaseExports(): FakeExportBucket
{
    $bucket = new FakeExportBucket;

    config()->set('sakala.two_factor.enabled', true);
    config()->set('sakala.database_exports.enabled', true);
    config()->set('filesystems.disks.'.DatabaseExportStorage::DISK.'.endpoint', EXPORT_ENDPOINT);
    config()->set('filesystems.disks.'.DatabaseExportStorage::DISK.'.key', 'export-key-id');
    config()->set('filesystems.disks.'.DatabaseExportStorage::DISK.'.secret', 'export-secret-key');
    config()->set('filesystems.disks.'.DatabaseExportStorage::DISK.'.handler', $bucket);
    Storage::forgetDisk(DatabaseExportStorage::DISK);

    return $bucket;
}

/** A database node that also runs the object storage and can export. */
function exportNode(array $overrides = []): AgentNode
{
    $node = databaseNode(overrides: [
        'capabilities' => [
            AgentCommandType::MANAGED_POSTGRES_CAPABILITY,
            AgentCommandType::MANAGED_S3_CAPABILITY,
            AgentCommandType::DATABASE_EXPORTS_CAPABILITY,
        ],
        ...$overrides,
    ]);
    $node->update(['metadata' => [
        ...$node->metadata,
        'object_storage' => ['endpoint' => EXPORT_ENDPOINT, 'region' => 'us-east-1', 'capacity_mb' => 3584, 'available' => true],
    ]]);

    return $node->refresh();
}

function exportsUrl(ManagedDatabase $database, string $suffix = ''): string
{
    return "/api/v1/app/workspaces/{$database->workspace_id}/databases/{$database->id}/exports{$suffix}";
}

/** Signs in as `$user`, whose session was confirmed `$secondsAgo`; null for a session that never was. */
function exportSession(User $user, ?int $secondsAgo = 0): void
{
    // Exports need two-factor authentication on, and then an admin has no powers without it.
    if ($user->role === UserRole::Admin && ! $user->hasTwoFactorEnabled()) {
        enrolInTwoFactor($user);
        $user->unsetRelation('twoFactor');
    }

    test()->withHeader('Origin', 'http://app.sakala.localhost:5173')->actingAs($user)->withSession($secondsAgo === null ? [] : [
        RecentAuthentication::SESSION_KEY => now()->getTimestamp() - $secondsAgo,
    ]);
}

function requestExport(ManagedDatabase $database, User $user): TestResponse
{
    exportSession($user);

    return test()->postJson(exportsUrl($database));
}

function exportCommand(DatabaseExport $export): AgentCommand
{
    return AgentCommand::query()->findOrFail($export->agent_command_id);
}

/** The node takes the export's command. */
function claimExport(DatabaseExport $export): AgentCommand
{
    $command = exportCommand($export);

    test()->withHeaders(databaseNodeHeaders($command->agentNode))
        ->postJson("/api/agent/v1/commands/{$command->id}/claim")
        ->assertSuccessful();

    return $command->refresh();
}

/** The node reports the file it uploaded. */
function completeExport(DatabaseExport $export, array $result = [], int $sizeBytes = 184_123_456): AgentCommand
{
    $command = exportCommand($export);

    test()->withHeaders(databaseNodeHeaders($command->agentNode))
        ->postJson("/api/agent/v1/commands/{$command->id}/complete", ['result' => [
            'database' => $export->database?->pg_database,
            'object_key' => $export->object_key,
            'size_bytes' => $sizeBytes,
            'sha256' => str_repeat('ab', 32),
            ...$result,
        ]])
        ->assertNoContent();

    return $command->refresh();
}

function failExport(DatabaseExport $export, string $code, string $message = 'failed'): AgentCommand
{
    $command = exportCommand($export);

    test()->withHeaders(databaseNodeHeaders($command->agentNode))
        ->postJson("/api/agent/v1/commands/{$command->id}/fail", ['error_code' => $code, 'error_message' => $message])
        ->assertNoContent();

    return $command->refresh();
}
