<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What quotas:check last saw of each quota of a workspace, and what it told
 * about it (docs/API_CONVENTIONS.md, Pemberitahuan kuota). A new table only,
 * written while SAKALA_QUOTA_NOTICES_ENABLED is on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspace_quota_states', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->string('quota', 32);
            // The bucket or Valkey store; empty for a quota of the workspace itself, so the unique key holds.
            $table->string('resource_id', 36)->default('');
            $table->unsignedBigInteger('used');
            // Null: no limit.
            $table->unsignedBigInteger('quota_limit')->nullable();
            // How close this crossing came; kept until use falls below the clearing share.
            $table->string('level', 16)->nullable();
            // Per channel: whether this crossing is still to be told, and what was told last and when.
            $table->boolean('app_pending')->default(false);
            $table->string('notified_level', 16)->nullable();
            $table->timestampTz('notified_at')->nullable();
            $table->boolean('email_pending')->default(false);
            $table->string('emailed_level', 16)->nullable();
            $table->timestampTz('emailed_at')->nullable();
            $table->timestampsTz();

            // One state per quota, so one crossing is told once. Also finds the rows of a workspace.
            $table->unique(['workspace_id', 'quota', 'resource_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_quota_states');
    }
};
