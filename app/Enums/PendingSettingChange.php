<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * A project setting that differs from what the active deployment was created
 * with (`pending_changes.settings` of ProjectResource, PendingChangesPresenter).
 * Each case is one deploy-relevant setting of DeploymentConfigFingerprint.
 */
enum PendingSettingChange: string
{
    case Branch = 'branch';

    /** `effective_port`: a configured port, or a newly detected one while none is configured. */
    case Port = 'port';

    case BuildCommand = 'build_command';

    case StartCommand = 'start_command';

    case ReleaseCommand = 'release_command';

    case RootDirectory = 'root_directory';

    case Replicas = 'replicas';
}
