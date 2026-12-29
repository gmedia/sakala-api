<?php

declare(strict_types=1);

use App\Console\Commands\AssignAgentCommandsCommand;
use App\Console\Commands\CheckBucketUsageCommand;
use App\Console\Commands\CheckCustomDomainsCommand;
use App\Console\Commands\CheckEdgeHealthCommand;
use App\Console\Commands\CheckValkeyUsageCommand;
use App\Console\Commands\CheckWorkspaceQuotasCommand;
use App\Console\Commands\CollectUsageSignalsCommand;
use App\Console\Commands\DetectSustainedCpuCommand;
use App\Console\Commands\DispatchSchedulesCommand;
use App\Console\Commands\EnforceDatabaseStorageQuotaCommand;
use App\Console\Commands\ExpireAgentCommandsCommand;
use App\Console\Commands\MarkOfflineAgentNodesCommand;
use App\Console\Commands\MeterUsageCommand;
use App\Console\Commands\PlatformHeartbeatCommand;
use App\Console\Commands\PruneAbuseReportsCommand;
use App\Console\Commands\PruneClassroomInvitationsCommand;
use App\Console\Commands\PruneDeploymentLogsCommand;
use App\Console\Commands\PruneNotificationsCommand;
use App\Console\Commands\PruneUptimeIncidentsCommand;
use App\Console\Commands\PruneUsageCommand;
use App\Console\Commands\PruneUsageSignalsCommand;
use App\Console\Commands\PruneWorkspaceInvitationsCommand;
use App\Console\Commands\PurgeDeletedProjectsCommand;
use App\Console\Commands\RollUpProjectMetricsCommand;
use App\Console\Commands\SettleInspectionHoldsCommand;
use App\Console\Commands\SleepIdleProjectsCommand;
use App\Console\Commands\SnapshotStorageUsageCommand;
use App\Console\Commands\SweepClassroomsCommand;
use App\Console\Commands\SweepDatabaseExportsCommand;
use App\Console\Commands\SweepInstitutionVerificationsCommand;
use App\Console\Commands\TakeAssignmentSnapshotsCommand;
use App\Console\Commands\UptimeSweepCommand;
use App\Models\UserTwoFactor;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Read by platform:health to tell that the scheduler runs. No overlap or
// one-server mutex, unlike the rest: a mutex left behind by a killed run would
// silence the heartbeat for a day, and writing it twice does no harm.
Schedule::command(PlatformHeartbeatCommand::class)
    ->everyMinute();

Schedule::command(AssignAgentCommandsCommand::class)
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command(ExpireAgentCommandsCommand::class)
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

// Fails held deployments at their deadline, and settles any whose
// SettleInspectionHoldsJob was lost.
Schedule::command(SettleInspectionHoldsCommand::class)
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

// Project schedules (ADR-022): records each due slot and starts its run.
// Does nothing while SAKALA_SCHEDULES_ENABLED is off.
Schedule::command(DispatchSchedulesCommand::class)
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command(MarkOfflineAgentNodesCommand::class)
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command(SleepIdleProjectsCommand::class)
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command(CheckEdgeHealthCommand::class)
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

// Database nodes report sizes with every heartbeat, so a minute keeps a
// workspace at most about a minute past its storage quota before the lock.
Schedule::command(EnforceDatabaseStorageQuotaCommand::class)
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

// Storage nodes report bucket usage at most once a minute, so a minute
// warns about a bucket near its quota soon after the node sees it.
Schedule::command(CheckBucketUsageCommand::class)
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

// Valkey nodes report store memory at most once a minute, so a minute warns
// about a store near its maxmemory soon after the node sees it (ADR-023).
Schedule::command(CheckValkeyUsageCommand::class)
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

// Counts of a workspace change when people act, so a quarter of an hour is
// soon enough. Only forgets while SAKALA_QUOTA_NOTICES_ENABLED is off.
Schedule::command(CheckWorkspaceQuotasCommand::class)
    ->everyFifteenMinutes()
    ->withoutOverlapping(30)
    ->onOneServer();

// Custom domains (ADR-024): each claim carries its own next_check_at (a
// pending claim every minute at first, an active one every 6 hours), so the
// sweep runs every minute and only checks the due ones. Nothing while
// SAKALA_CUSTOM_DOMAINS_ENABLED is off.
Schedule::command(CheckCustomDomainsCommand::class)
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

// Campus verifications (ADR-025): reminders, grace, and expiry. Each step
// is recorded on the claim, so hourly keeps the dates within an hour and a
// repeated run does nothing twice. Nothing while
// SAKALA_CAMPUS_VERIFICATION_ENABLED is off.
Schedule::command(SweepInstitutionVerificationsCommand::class)
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

// Sakala Learn deadline snapshots (ADR-026, slice A6): counts only, once
// per assignment per deadline. Every minute, so the counts are taken within
// about a minute of `due_at`, before late deploys change them much. Runs even
// while SAKALA_LEARN_ENABLED is off: the end-of-class sweep keeps running
// then too, and a deadline that passes unseen cannot be counted later.
Schedule::command(TakeAssignmentSnapshotsCommand::class)
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

// Files of "Unduh isi database" past their 24 hours, and objects without a
// live export. A link refuses an expired file by itself, so a quarter of an
// hour only bounds how long the file outlives its promise. Runs whatever
// SAKALA_DATABASE_EXPORTS_ENABLED says: turned off, files still have to go.
Schedule::command(SweepDatabaseExportsCommand::class)
    ->everyFifteenMinutes()
    ->withoutOverlapping(30)
    ->onOneServer();

// Recomputes the previous and current hour, so every five minutes keeps the
// 7d and 30d ranges at most five minutes behind.
Schedule::command(RollUpProjectMetricsCommand::class)
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Usage metering (docs/USAGE_METERING.md). Both do nothing while
// SAKALA_USAGE_METERING_ENABLED is off. Sizes are only kept as a latest value,
// so each hour is sampled in that hour; five past, once nodes have reported.
// The database already lets only one run write an hour or a day, so the mutex
// expires early: one left behind by a killed run would cost a day of samples.
Schedule::command(SnapshotStorageUsageCommand::class)
    ->hourlyAt(5)
    ->withoutOverlapping(30)
    ->onOneServer();

// Yesterday at 00.30 WIB, after late samples (10 minutes) and the metric
// roll-up. Hourly, because a run that finds nothing to do is cheap and one
// that was missed is then caught up within the hour.
Schedule::command(MeterUsageCommand::class)
    ->hourlyAt(30)
    ->withoutOverlapping(30)
    ->onOneServer();

// Usage past SAKALA_USAGE_RETENTION_MONTHS. Runs whether or not metering is on.
Schedule::command(PruneUsageCommand::class)
    ->daily()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command(CollectUsageSignalsCommand::class)
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command(PruneUsageSignalsCommand::class)
    ->daily()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command(PruneDeploymentLogsCommand::class)
    ->daily()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command(PruneNotificationsCommand::class)
    ->daily()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command(PurgeDeletedProjectsCommand::class)
    ->daily()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command(PruneWorkspaceInvitationsCommand::class)
    ->daily()
    ->withoutOverlapping()
    ->onOneServer();

// Class invitations expired more than 30 days ago go with their names,
// addresses, and student numbers (ADR-026). Runs whether or not
// SAKALA_LEARN_ENABLED is on: it only deletes personal data past retention.
Schedule::command(PruneClassroomInvitationsCommand::class)
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

// The end of classes (ADR-026): reminders, archive with projects asleep,
// purge reminders, purge, and seats of removed participants. Each step is
// recorded on the class or enrollment, so hourly keeps the dates within an
// hour and a repeated run does nothing twice. Runs whether or not
// SAKALA_LEARN_ENABLED is on: the retention participants were told must hold.
Schedule::command(SweepClassroomsCommand::class)
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

// Projects whose node stopped sending uptime checks are no longer
// monitored, and their open incident ends without an email. Nothing while
// SAKALA_UPTIME_ALERTS_ENABLED is off.
Schedule::command(UptimeSweepCommand::class)
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

// Uptime incidents that ended past SAKALA_UPTIME_INCIDENT_RETENTION_DAYS.
// Runs whether or not uptime alerts are on.
Schedule::command(PruneUptimeIncidentsCommand::class)
    ->daily()
    ->withoutOverlapping()
    ->onOneServer();

// Containers at their CPU limit for an hour (docs/ABUSE.md). Nothing while
// SAKALA_ABUSE_CPU_DETECTION_ENABLED is off.
Schedule::command(DetectSustainedCpuCommand::class)
    ->everyTenMinutes()
    ->withoutOverlapping(30)
    ->onOneServer();

// Abuse reports closed more than 12 months ago, and outbound connection counts
// older than 14 days (docs/ABUSE.md). Runs whatever the flags say: the
// retention holds either way.
Schedule::command(PruneAbuseReportsCommand::class)
    ->daily()
    ->withoutOverlapping()
    ->onOneServer();

// Personal access tokens (api #130) more than 30 days past their expiry.
// Until then the Console lists them as "Sudah berakhir". Sanctum's own
// command; runs whether or not SAKALA_API_TOKENS_ENABLED is on.
Schedule::command('sanctum:prune-expired', ['--hours' => 720])
    ->daily()
    ->withoutOverlapping()
    ->onOneServer();

// Two-factor secrets nobody confirmed within 15 minutes. Runs whether or not
// SAKALA_TWO_FACTOR_ENABLED is on.
Schedule::command('model:prune', ['--model' => [UserTwoFactor::class]])
    ->daily()
    ->withoutOverlapping()
    ->onOneServer();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
