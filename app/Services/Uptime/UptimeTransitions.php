<?php

declare(strict_types=1);

namespace App\Services\Uptime;

use App\Data\Notification\ProjectAlertMailData;
use App\Data\Notification\UptimeAlertMailData;
use App\Enums\NotificationCategory;
use App\Enums\ProjectAlert;
use App\Enums\UptimeFailureReason;
use App\Enums\UptimeIncidentEndReason;
use App\Enums\UptimeStatus;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\ProjectUptimeIncident;
use App\Models\ProjectUptimeState;
use App\Notifications\Messages\SakalaMailMessage;
use App\Services\Notification\UserNotifier;
use Carbon\CarbonImmutable;
use Closure;

/**
 * The three moves of the uptime state machine that open or close an
 * incident: going down, recovering, and no longer being monitored. Callers
 * hold the state row lock inside a transaction and save the state after.
 * In-app notifications and emails go out after the commit (UserNotifier).
 */
final class UptimeTransitions
{
    public function __construct(
        private readonly UserNotifier $notifier,
    ) {}

    /**
     * Failed checks in a row reached the threshold: open an incident from the
     * first failed check, tell owners and members in the app, and email
     * owners and the requester.
     *
     * When the heartbeat carries a complete crash report, a crashing app
     * never gets here: that report, applied first, makes the project
     * `crashed`, which is not monitored, or clears `crash_notified_at`. So
     * the mark is not consulted. It can only still be set here when crash
     * reports went missing or were truncated since a restart, and then it
     * may be left from the crash before the restart; it is no reason to
     * hide a down.
     */
    public function goDown(ProjectUptimeState $state, Project $project, Deployment $deployment): void
    {
        $since = $state->failing_since ?? CarbonImmutable::now();
        $reason = $state->last_failure_reason ?? UptimeFailureReason::NoConnection;

        $incident = ProjectUptimeIncident::query()->create([
            'project_id' => $project->id,
            'deployment_id' => $deployment->id,
            'started_at' => $since,
            'reason' => $reason,
            'status_code' => $state->last_status_code,
        ]);

        $state->fill([
            'status' => UptimeStatus::Down,
            'status_since' => $since,
            'open_incident_id' => $incident->id,
        ]);

        $this->notifier->sendToProject(
            $project,
            NotificationCategory::ProjectUptime,
            'Aplikasi tidak menjawab',
            "{$project->name} tidak menjawab pemeriksaan Sakala sejak ".SakalaMailMessage::wibClock($since).'. Buka log runtime untuk melihat pesan terakhirnya, lalu restart atau deploy ulang.',
            $deployment->id,
        );

        $this->notifier->emailProject(
            $project,
            new ProjectAlertMailData(
                alert: ProjectAlert::AppUnreachable,
                projectId: $project->id,
                projectName: $project->name,
                deploymentId: $deployment->id,
                deploymentSequence: $deployment->sequence,
                uptime: new UptimeAlertMailData(
                    since: $since,
                    failures: $state->consecutive_failures,
                    reason: $reason,
                    statusCode: $state->last_status_code,
                ),
            ),
            $deployment->requester,
            $this->markSent($incident, 'notified_at'),
        );
    }

    /**
     * Answered checks in a row reached the threshold: close the incident as
     * recovered and tell owners and members in the app. The recovery email
     * only follows a down email that was actually sent.
     */
    public function recover(ProjectUptimeState $state, Project $project, Deployment $deployment, CarbonImmutable $at): void
    {
        $incident = $this->openIncident($state);

        $state->fill([
            'status' => UptimeStatus::Up,
            'status_since' => $at,
            'open_incident_id' => null,
        ]);

        if ($incident === null) {
            return;
        }

        $incident->fill([
            'ended_at' => $at,
            'ended_reason' => UptimeIncidentEndReason::Recovered,
        ]);

        $this->notifier->sendToProject(
            $project,
            NotificationCategory::ProjectUptime,
            'Aplikasi menjawab lagi',
            "{$project->name} menjawab pemeriksaan Sakala lagi sejak ".SakalaMailMessage::wibClock($at).'.',
            $deployment->id,
        );

        if ($incident->notified_at !== null) {
            $this->notifier->emailProject($project, new ProjectAlertMailData(
                alert: ProjectAlert::AppRecovered,
                projectId: $project->id,
                projectName: $project->name,
                deploymentId: $deployment->id,
                deploymentSequence: $deployment->sequence,
                uptime: new UptimeAlertMailData(
                    since: $incident->started_at,
                    failures: $state->consecutive_failures,
                    reason: $incident->reason,
                    statusCode: $incident->status_code,
                    recoveredAt: $at,
                ),
            ), $deployment->requester, $this->markSent($incident, 'recovery_notified_at'));
        }

        $incident->save();
    }

    /**
     * Checks stopped counting (sleep, stop, deploy, crash, suspension, or no
     * recent checks): the state forgets its run, and an open incident ends
     * without an email, since nobody knows whether the app answers.
     */
    public function stopMonitoring(ProjectUptimeState $state, CarbonImmutable $at): void
    {
        $incident = $this->openIncident($state);

        $incident?->update([
            'ended_at' => $at,
            'ended_reason' => UptimeIncidentEndReason::NotMonitored,
        ]);

        $state->fill([
            'status' => UptimeStatus::NotMonitored,
            'status_since' => $at,
            'consecutive_failures' => 0,
            'consecutive_successes' => 0,
            'failing_since' => null,
            'open_incident_id' => null,
        ]);
    }

    /**
     * After the commit, when the email went to at least one recipient:
     * record when, once.
     *
     * @param  'notified_at'|'recovery_notified_at'  $column
     * @return Closure(): void
     */
    private function markSent(ProjectUptimeIncident $incident, string $column): Closure
    {
        return static function () use ($incident, $column): void {
            ProjectUptimeIncident::query()
                ->whereKey($incident->id)
                ->whereNull($column)
                ->update([$column => CarbonImmutable::now()]);
        };
    }

    private function openIncident(ProjectUptimeState $state): ?ProjectUptimeIncident
    {
        return $state->open_incident_id === null
            ? null
            : ProjectUptimeIncident::query()->lockForUpdate()->find($state->open_incident_id);
    }
}
