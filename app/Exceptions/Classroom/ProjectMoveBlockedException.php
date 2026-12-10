<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

use App\Enums\ManagedResourceType;
use App\Enums\ProjectMoveBlockReason;

/**
 * The project cannot leave its class seat right now (ADR-026, slice A5).
 * Nothing moved; `reason` says what to do first.
 */
final class ProjectMoveBlockedException extends ClassroomRuleException
{
    public const CODE = 'PROJECT_MOVE_BLOCKED';

    public const STATUS = 409;

    public const CONTEXT = ['reason' => 'string', 'resource_type' => 'nullable-string', 'resource_name' => 'nullable-string'];

    public const DESCRIPTION = 'Nothing moved. `reason`: `deployment_in_progress` (a deployment of the project is queued or running; try again once it ends), `resource_shared` (the attached database, bucket, or Valkey store is also attached to another project of the seat; detach it there first), or `name_taken` (the personal workspace already has a resource of that type with that name; rename one first). `resource_type` (`database`, `bucket`, `valkey`) and `resource_name` name the resource for the last two, and are null for `deployment_in_progress`.';

    private function __construct(
        public readonly ProjectMoveBlockReason $reason,
        public readonly ?ManagedResourceType $resourceType,
        public readonly ?string $resourceName,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function deploymentInProgress(): self
    {
        return new self(ProjectMoveBlockReason::DeploymentInProgress, null, null, 'Proyek ini sedang di-deploy. Pindahkan setelah deployment-nya selesai.');
    }

    public static function resourceShared(ManagedResourceType $type, string $name): self
    {
        return new self(ProjectMoveBlockReason::ResourceShared, $type, $name, sprintf(
            '%s %s juga dipakai proyek lain di ruang ini, jadi tidak bisa ikut pindah. Lepaskan dari proyek lain itu dulu.',
            self::label($type),
            $name,
        ));
    }

    public static function nameTaken(ManagedResourceType $type, string $name): self
    {
        return new self(ProjectMoveBlockReason::NameTaken, $type, $name, sprintf(
            'Workspace pribadimu sudah punya %s bernama %s. Ganti salah satu namanya dulu.',
            strtolower(self::label($type)),
            $name,
        ));
    }

    /** @return array{reason: string, resource_type: string|null, resource_name: string|null} */
    public function context(): array
    {
        return [
            'reason' => $this->reason->value,
            'resource_type' => $this->resourceType?->value,
            'resource_name' => $this->resourceName,
        ];
    }

    private static function label(ManagedResourceType $type): string
    {
        return match ($type) {
            ManagedResourceType::Database => 'Database',
            ManagedResourceType::Bucket => 'Bucket',
            ManagedResourceType::Valkey => 'Valkey',
        };
    }
}
