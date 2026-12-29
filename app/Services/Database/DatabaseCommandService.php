<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\DatabaseExtension;
use App\Models\AgentCommand;
use App\Models\ManagedDatabase;
use App\Services\Agent\AgentCommandPayloadMaterializer;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Creates the agent commands for one managed database. Every command is
 * pinned to the node that hosts the database and, but for an export, waits
 * for it without a deadline, like a deployment waiting for its node. A password travels
 * encrypted in `agent_commands.payload` and is decrypted only on the wire to
 * that node (AgentCommandPayloadMaterializer).
 *
 * Payloads (additive within protocol revision 4):
 *
 * - CreateDatabase: `database`, `role`, `password`
 * - DropDatabase: `database`, `role`
 * - RotateDatabasePassword: `role`, `password`
 * - LockDatabase, UnlockDatabase: `database`
 * - InstallDatabaseExtension: `database`, `extension`
 * - ExportDatabase: `database`, `role`, `upload_url`, `limits`; the only one
 *   that gives up waiting, because an owner is waiting for it
 *
 * These are exactly the agent's payloads (sakala-agent
 * `examples/commands/database-commands.json` and `export-database.json`).
 */
final class DatabaseCommandService
{
    /** Payload key of the database name on the node. */
    public const DATABASE_KEY = 'database';

    /** Payload key of the login role on the node. */
    public const ROLE_KEY = 'role';

    /** Payload key of the extension InstallDatabaseExtension installs. */
    public const EXTENSION_KEY = 'extension';

    /** Payload key of the limits of ExportDatabase. */
    public const LIMITS_KEY = 'limits';

    public function create(ManagedDatabase $database, string $password): AgentCommand
    {
        return $this->dispatch($database, AgentCommandType::CreateDatabase, [
            self::DATABASE_KEY => $database->pg_database,
            self::ROLE_KEY => $database->pg_role,
            AgentCommandPayloadMaterializer::PASSWORD_KEY => Crypt::encryptString($password),
        ]);
    }

    public function drop(ManagedDatabase $database): AgentCommand
    {
        return $this->dispatch($database, AgentCommandType::DropDatabase, [
            self::DATABASE_KEY => $database->pg_database,
            self::ROLE_KEY => $database->pg_role,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $requestContext  What the control plane does once the node reports
     *                                                     (CredentialRotation); never sent to the node.
     */
    public function rotatePassword(ManagedDatabase $database, string $password, ?array $requestContext = null): AgentCommand
    {
        return $this->dispatch($database, AgentCommandType::RotateDatabasePassword, [
            self::ROLE_KEY => $database->pg_role,
            AgentCommandPayloadMaterializer::PASSWORD_KEY => Crypt::encryptString($password),
        ], $requestContext);
    }

    public function lock(ManagedDatabase $database): AgentCommand
    {
        return $this->dispatch($database, AgentCommandType::LockDatabase, [
            self::DATABASE_KEY => $database->pg_database,
        ]);
    }

    public function unlock(ManagedDatabase $database): AgentCommand
    {
        return $this->dispatch($database, AgentCommandType::UnlockDatabase, [
            self::DATABASE_KEY => $database->pg_database,
        ]);
    }

    public function installExtension(ManagedDatabase $database, DatabaseExtension $extension): AgentCommand
    {
        return $this->dispatch($database, AgentCommandType::InstallDatabaseExtension, [
            self::DATABASE_KEY => $database->pg_database,
            self::EXTENSION_KEY => $extension->value,
        ]);
    }

    /** @param  string  $uploadUrl  Presigned for one object; a credential, stored encrypted. */
    public function export(ManagedDatabase $database, string $uploadUrl): AgentCommand
    {
        return $this->dispatch($database, AgentCommandType::ExportDatabase, [
            self::DATABASE_KEY => $database->pg_database,
            self::ROLE_KEY => $database->pg_role,
            AgentCommandPayloadMaterializer::UPLOAD_URL_KEY => Crypt::encryptString($uploadUrl),
            self::LIMITS_KEY => [
                'database_bytes' => DatabaseExportRules::maxDatabaseBytes(),
                'file_bytes' => DatabaseExportRules::maxFileBytes(),
                'timeout_seconds' => DatabaseExportRules::DUMP_TIMEOUT_SECONDS,
            ],
        ], expiresAt: now()->addMinutes(DatabaseExportRules::QUEUE_MINUTES));
    }

    /** The presigned URL an ExportDatabase carries, or null for another command, or one whose URL was erased. */
    public function uploadUrlOf(AgentCommand $command): ?string
    {
        if (! $command->type->carriesUploadUrl()) {
            return null;
        }

        $encrypted = $command->payload[AgentCommandPayloadMaterializer::UPLOAD_URL_KEY] ?? null;

        return is_string($encrypted) ? Crypt::decryptString($encrypted) : null;
    }

    /** Remove the presigned URL of an ExportDatabase that can no longer run. */
    public function eraseUploadUrl(AgentCommand $command): void
    {
        $payload = $command->payload ?? [];
        unset($payload[AgentCommandPayloadMaterializer::UPLOAD_URL_KEY]);
        $command->update(['payload' => $payload]);
    }

    /** The open install of the extension for the database, if any. */
    public function openExtensionInstall(ManagedDatabase $database, DatabaseExtension $extension): ?AgentCommand
    {
        return $database->commands()
            ->where('type', AgentCommandType::InstallDatabaseExtension)
            ->whereIn('status', AgentCommandStatus::openCases())
            ->where('payload->'.self::EXTENSION_KEY, $extension->value)
            ->first();
    }

    /**
     * The password a CreateDatabase or RotateDatabasePassword carries, or null
     * for another command, or one whose password was already erased.
     */
    public function passwordOf(AgentCommand $command): ?string
    {
        if (! $command->type->carriesDatabasePassword()) {
            return null;
        }

        $encrypted = $command->payload[AgentCommandPayloadMaterializer::PASSWORD_KEY] ?? null;

        return is_string($encrypted) ? Crypt::decryptString($encrypted) : null;
    }

    /**
     * Remove every password copy from the database's commands, once the
     * database is dropped and none of them can run again.
     */
    public function erasePasswords(ManagedDatabase $database): void
    {
        $database->commands()
            ->whereIn('type', [AgentCommandType::CreateDatabase, AgentCommandType::RotateDatabasePassword])
            ->get()
            ->each(static function (AgentCommand $command): void {
                $payload = $command->payload ?? [];
                unset($payload[AgentCommandPayloadMaterializer::PASSWORD_KEY]);
                $command->update(['payload' => $payload]);
            });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>|null  $requestContext
     */
    private function dispatch(ManagedDatabase $database, AgentCommandType $type, array $payload, ?array $requestContext = null, ?CarbonInterface $expiresAt = null): AgentCommand
    {
        return AgentCommand::query()->create([
            'database_id' => $database->id,
            'agent_node_id' => $database->node_id,
            'type' => $type,
            'status' => AgentCommandStatus::Pending,
            'payload' => $payload,
            'request_context' => $requestContext,
            'idempotency_key' => (string) Str::uuid(),
            'available_at' => now(),
            // Without one it waits for the database's node however long that is
            // offline: the database cannot move to another node.
            'expires_at' => $expiresAt,
        ]);
    }
}
