<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Usage metering (docs/USAGE_METERING.md): what each project and workspace
 * used per WIB day, and the node data it is checked against. Written only
 * while SAKALA_USAGE_METERING_ENABLED is on; only new tables, so the release
 * before this one is not affected.
 *
 * What a person's workspace used goes with the workspace (cascade). A purged
 * project keeps its days as an ID without a name, hence no foreign key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_node_capacity_hours', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('agent_node_id')->constrained('agent_nodes')->cascadeOnDelete();
            // Start of the hour, UTC.
            $table->timestampTz('hour');
            $table->unsignedInteger('heartbeat_count');
            // Seconds between two heartbeats, neither late nor without a container count.
            $table->unsignedInteger('covered_seconds');
            $table->unsignedBigInteger('active_workload_seconds');
            // Minutes in which the node took a metrics sample, an empty one included.
            $table->unsignedSmallInteger('sampled_minutes');
            $table->timestampTz('last_sampled_minute')->nullable();
            // Latest total the node reported in the hour.
            $table->unsignedBigInteger('database_bytes')->nullable();
            $table->unsignedBigInteger('bucket_bytes')->nullable();
            // Null: the hour's minute rows never reached project_metric_hours.
            $table->timestampTz('metrics_rolled_up_at')->nullable();

            $table->unique(['agent_node_id', 'hour']);
            // Metering reads one day of every node; prune deletes by age.
            $table->index('hour');
        });

        // One row per hour the storage snapshot ran, so an hour without
        // samples can be told apart from an hour that was never looked at.
        Schema::create('usage_storage_snapshots', function (Blueprint $table): void {
            $table->timestampTz('hour')->primary();
            $table->timestampTz('taken_at');
        });

        Schema::create('workspace_storage_samples', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->string('kind', 32);
            $table->timestampTz('hour');
            // Null: a resource of this kind had no fresh reading.
            $table->unsignedBigInteger('bytes')->nullable();

            $table->unique(['workspace_id', 'kind', 'hour']);
            $table->index('hour');
        });

        Schema::create('agent_node_storage_samples', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('agent_node_id')->constrained('agent_nodes')->cascadeOnDelete();
            $table->string('kind', 32);
            $table->timestampTz('hour');
            // What the API knows on the node, and what the node reported in total.
            $table->unsignedBigInteger('attributed_bytes')->nullable();
            $table->unsignedBigInteger('reported_bytes')->nullable();

            $table->unique(['agent_node_id', 'kind', 'hour']);
            $table->index('hour');
        });

        // The journal: one row per day metering dealt with.
        Schema::create('usage_days', function (Blueprint $table): void {
            $table->date('day')->primary();
            $table->string('status', 16);
            // Hours of the day with a storage snapshot, 0 to 24.
            $table->unsignedSmallInteger('storage_hours');
            $table->timestampTz('computed_at');
            $table->timestampTz('closed_at')->nullable();
        });

        Schema::create('project_usage_days', function (Blueprint $table): void {
            $table->id();
            // No foreign key: the day outlives the purged project.
            $table->uuid('project_id');
            $table->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $this->usageColumns($table);

            $table->unique(['project_id', 'day']);
            // The workspace's days, and the cascade when it is deleted.
            $table->index(['workspace_id', 'day']);
            $table->index('day');
        });

        Schema::create('workspace_usage_days', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $this->usageColumns($table);
            $table->unsignedBigInteger('database_bytes_max');
            $table->unsignedBigInteger('database_byte_hours');
            $table->unsignedBigInteger('bucket_bytes_max');
            $table->unsignedBigInteger('bucket_byte_hours');
            $table->unsignedBigInteger('valkey_used_bytes_max');
            $table->unsignedBigInteger('valkey_reserved_byte_hours');
            $table->decimal('storage_coverage_ratio', 5, 4);

            $table->unique(['workspace_id', 'day']);
            $table->index('day');
        });

        Schema::create('usage_reconciliations', function (Blueprint $table): void {
            $table->id();
            $table->date('day');
            // No foreign key: evidence outlives a removed node.
            $table->uuid('agent_node_id');
            $table->string('metric', 32);
            $table->decimal('metered', 20, 2)->nullable();
            $table->decimal('observed', 20, 2)->nullable();
            $table->decimal('variance_ratio', 8, 4)->nullable();
            $table->decimal('coverage_ratio', 5, 4);
            $table->string('status', 16);

            $table->unique(['day', 'agent_node_id', 'metric']);
        });
    }

    public function down(): void
    {
        foreach ([
            'usage_reconciliations',
            'workspace_usage_days',
            'project_usage_days',
            'usage_days',
            'agent_node_storage_samples',
            'workspace_storage_samples',
            'usage_storage_snapshots',
            'agent_node_capacity_hours',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function usageColumns(Blueprint $table): void
    {
        // WIB day.
        $table->date('day');
        $table->unsignedInteger('web_container_minutes');
        $table->unsignedInteger('worker_container_minutes');
        $table->unsignedInteger('job_seconds');
        $table->unsignedInteger('build_seconds');
        $table->unsignedBigInteger('memory_mb_minutes');
        $table->decimal('cpu_core_minutes', 14, 4);
        // Null: no container ran or should have run.
        $table->decimal('coverage_ratio', 5, 4)->nullable();
        $table->timestampTz('computed_at');
    }
};
