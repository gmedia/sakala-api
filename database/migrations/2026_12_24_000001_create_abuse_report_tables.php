<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Abuse reports and their timeline (docs/ABUSE.md). New tables only, written
 * while SAKALA_ABUSE_REPORTS_ENABLED is on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('abuse_reports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('reference', 16)->unique();
            $table->string('source', 32);
            $table->string('category', 32);
            $table->string('status', 16);
            $table->string('severity', 16)->nullable();

            $table->text('target_url')->nullable();
            $table->string('target_host', 253)->nullable();
            $table->foreignUuid('project_id')->nullable()->constrained('projects')->nullOnDelete();
            // The workspace that had the project when it was matched. No foreign key: the
            // report outlives it, and inserting one must not wait on workspace locks.
            $table->uuid('workspace_id')->nullable();

            // Encrypted. Never shown to the people of the project.
            $table->text('reporter_email')->nullable();
            $table->text('reporter_name')->nullable();
            $table->text('description')->nullable();
            $table->jsonb('evidence')->nullable();

            // A detector that finds the same thing again updates its open report.
            $table->unsignedInteger('occurrences')->default(1);
            $table->timestampTz('first_seen_at');
            $table->timestampTz('last_seen_at');

            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->text('resolution')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resolved_at')->nullable();
            $table->uuid('duplicate_of')->nullable();
            $table->foreignId('project_control_request_id')->nullable()->constrained('project_control_requests')->nullOnDelete();

            // SHA-256 of the one-time token or key a submission came with: a double submit is one report.
            $table->string('submission_key', 64)->nullable()->unique();
            $table->timestampsTz();

            // The admin list by status, newest first, and platform:health.
            $table->index(['status', 'created_at']);
            // Reports of one project, and the foreign keys when their row is deleted.
            $table->index('project_id');
            $table->index('project_control_request_id');
            $table->index('duplicate_of');
            // abuse:prune.
            $table->index('resolved_at');
        });

        Schema::table('abuse_reports', function (Blueprint $table): void {
            $table->foreign('duplicate_of')->references('id')->on('abuse_reports')->nullOnDelete();
        });

        // One open report per project and category for a detector, whatever runs at the
        // same moment. People's reports are never merged: each has its own reporter.
        DB::statement("CREATE UNIQUE INDEX abuse_reports_open_detector_unique
             ON abuse_reports (project_id, source, category)
             WHERE status IN ('new', 'triaging') AND source IN ('detector_egress', 'detector_cpu')");

        Schema::create('abuse_report_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('abuse_report_id')->constrained('abuse_reports')->cascadeOnDelete();
            $table->string('type', 32);
            // Null for the public form and for an account that is gone.
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestampTz('created_at');

            $table->index(['abuse_report_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('abuse_report_events');
        Schema::dropIfExists('abuse_reports');
    }
};
