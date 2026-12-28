<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Pushes that wait for a free deployment or build slot (docs/API_CONVENTIONS.md, "Push yang menunggu giliran"). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('waiting_pushes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // At most one waiting push per project.
            $table->foreignUuid('project_id')->unique()->constrained()->cascadeOnDelete();
            // The workspace when the push arrived; a project that moved since does not deploy it.
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->uuid('delivery_id');
            $table->string('branch');
            $table->string('commit_sha', 40);
            $table->string('commit_message', 500)->nullable();
            $table->string('pusher_name')->nullable();
            $table->string('before_sha', 40)->nullable();
            $table->timestampTz('pushed_at')->nullable();
            $table->string('waiting_for', 40);
            $table->timestampTz('waiting_since');
            $table->timestampTz('received_at');
            $table->timestampTz('not_before')->nullable();
            $table->timestampsTz();

            // The queue of one workspace, longest waiting first.
            $table->index(['workspace_id', 'waiting_since']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('waiting_pushes');
    }
};
