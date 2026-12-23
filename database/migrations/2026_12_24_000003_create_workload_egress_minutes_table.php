<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** New outbound connections per project and minute, and suspensions the platform makes by itself (docs/ABUSE.md). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workload_egress_minutes', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('project_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('agent_node_id')->constrained()->cascadeOnDelete();
            // End of the minute on the node's clock. It names the report, so a repeated heartbeat adds nothing.
            $table->timestampTz('ended_at');
            $table->unsignedSmallInteger('observed_seconds');
            // Null: the node could not tell.
            $table->unsignedBigInteger('lost_events')->nullable();
            $table->unsignedSmallInteger('containers');
            $table->unsignedBigInteger('new_conns');
            $table->unsignedBigInteger('distinct_dst_ips');
            $table->unsignedBigInteger('distinct_dst_pairs');
            $table->unsignedBigInteger('distinct_dst_ports');
            $table->unsignedBigInteger('off_web_pairs');
            $table->boolean('distinct_capped');
            $table->jsonb('top_dst_ports');

            $table->unique(['project_id', 'agent_node_id', 'ended_at']);
            // The cascade, and which projects a repeated report already has.
            $table->index(['agent_node_id', 'ended_at']);
            // abuse:prune.
            $table->index('ended_at');
        });

        // Null for a suspension the platform made: `actor_type` is then `system`.
        Schema::table('project_control_requests', function (Blueprint $table): void {
            $table->unsignedBigInteger('actor_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // The code before this migration expects an account behind every request.
        DB::table('project_control_requests')->whereNull('actor_id')->update(['actor_id' => 0]);

        Schema::table('project_control_requests', function (Blueprint $table): void {
            $table->unsignedBigInteger('actor_id')->nullable(false)->change();
        });

        Schema::dropIfExists('workload_egress_minutes');
    }
};
