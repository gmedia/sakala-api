<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Uptime alerts: what the agent's checks say about each project's app.
 *
 * `project_uptime_states` holds one row per project, written by the
 * heartbeat (RecordWorkloadProbesAction) under the node lock and by
 * uptime:sweep. `failing_since` is the first failed check of the current run
 * of failures, which the down email and the incident start from.
 * `project_uptime_incidents` keeps every time an app was down, ended ones for
 * SAKALA_UPTIME_INCIDENT_RETENTION_DAYS (uptime:prune). Both go with their
 * project; an incident outlives the deployment it started on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_uptime_incidents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('project_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('deployment_id')->nullable()->constrained()->nullOnDelete();
            $table->timestampTz('started_at');
            $table->timestampTz('ended_at')->nullable();
            $table->string('reason', 32);
            $table->unsignedSmallInteger('status_code')->nullable();
            // When the down email went to at least one recipient; the
            // recovery email is only sent when it did.
            $table->timestampTz('notified_at')->nullable();
            $table->timestampTz('recovery_notified_at')->nullable();
            $table->string('ended_reason', 32)->nullable();
            $table->timestampsTz();

            // The uptime endpoint: a project's incidents, newest first.
            $table->index(['project_id', 'started_at']);
            // uptime:prune: incidents ended before the retention.
            $table->index('ended_at');
        });

        Schema::create('project_uptime_states', function (Blueprint $table): void {
            $table->foreignUuid('project_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('status', 16);
            $table->foreignUuid('deployment_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('consecutive_failures')->default(0);
            $table->unsignedSmallInteger('consecutive_successes')->default(0);
            $table->timestampTz('failing_since')->nullable();
            $table->timestampTz('status_since');
            $table->timestampTz('last_checked_at');
            $table->string('last_failure_reason', 32)->nullable();
            $table->unsignedSmallInteger('last_status_code')->nullable();
            $table->timestampTz('last_failure_at')->nullable();
            $table->foreignUuid('open_incident_id')->nullable()->constrained('project_uptime_incidents')->nullOnDelete();
            $table->timestampsTz();

            // uptime:sweep: monitored states without a recent check.
            $table->index(['status', 'last_checked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_uptime_states');
        Schema::dropIfExists('project_uptime_incidents');
    }
};
