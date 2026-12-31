<?php

declare(strict_types=1);

namespace App\Enums;

enum DeploymentStatus: string
{
    case Queued = 'queued';
    case Cloning = 'cloning';
    case Analyzing = 'analyzing';
    case Building = 'building';
    case Releasing = 'releasing';
    case Deploying = 'deploying';
    case Routing = 'routing';
    case HealthChecking = 'health_checking';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Succeeded,
            self::Failed,
            self::Cancelled => true,

            default => false,
        };
    }

    public function isActive(): bool
    {
        return ! $this->isTerminal();
    }

    /**
     * Position in the forward lifecycle. Terminal states share the highest
     * rank so they are never "behind" an active state. Health comes before
     * routing because the agent only activates the route for an app that
     * answered its probe.
     */
    public function order(): int
    {
        return match ($this) {
            self::Queued => 0,
            self::Cloning => 1,
            self::Analyzing => 2,
            self::Building => 3,
            self::Releasing => 4,
            self::Deploying => 5,
            self::HealthChecking => 6,
            self::Routing => 7,
            self::Succeeded,
            self::Failed,
            self::Cancelled => 8,
        };
    }

    /**
     * Map a DeployProject event reported by the agent to the deployment
     * phase it announces. `succeeded` is never derived from an event; only
     * the command completion is authoritative for that. Events that carry no
     * phase (resources resolved, command claimed, ...) return null, and so do
     * unknown ones: they are stored on the timeline without changing status.
     * `deployment.runtime.ready` is such an event: it says the route is live
     * and cleanup finished, not that routing began.
     *
     * Older agents do not send the analysis, release, health, and route
     * events, so a deployment may skip those statuses. Transitions only move
     * forward, and completion is valid from any active status.
     */
    public static function fromAgentEventType(string $type): ?self
    {
        return match ($type) {
            'deployment.checkout.started' => self::Cloning,
            'deployment.analysis.started' => self::Analyzing,
            'deployment.build.started' => self::Building,
            'deployment.release.started' => self::Releasing,
            'deployment.container.started' => self::Deploying,
            'deployment.health.started' => self::HealthChecking,
            'deployment.route.started' => self::Routing,
            default => null,
        };
    }

    /** The Indonesian stage name the console shows on the deployment timeline, used in emails. */
    public function label(): string
    {
        return match ($this) {
            self::Queued => 'Menunggu antrean',
            self::Cloning => 'Menyalin repository',
            self::Analyzing => 'Menganalisis proyek',
            self::Building => 'Build proyek',
            self::Releasing => 'Menjalankan perintah rilis',
            self::Deploying => 'Deploy proyek',
            self::HealthChecking => 'Mengecek aplikasi',
            self::Routing => 'Menyiapkan routing',
            self::Succeeded => 'Berhasil',
            self::Failed => 'Gagal',
            self::Cancelled => 'Dibatalkan',
        };
    }

    /**
     * @return array<int, self>
     */
    public static function activeCases(): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $status) => $status->isActive()
        ));
    }
}
