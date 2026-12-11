<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Runtime log search: what each project's runtime lines used of its daily
 * budget (RuntimeLogBudget). One row per project and UTC day, upserted and
 * locked inside the log ingest transaction while the feature is on.
 * `cap_noticed_at` is when the budget was reached and the one notice line of
 * the day was stored. pilot:prune-logs deletes rows older than the retention
 * plus one day.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_runtime_log_days', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('project_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->unsignedBigInteger('bytes')->default(0);
            $table->unsignedInteger('lines')->default(0);
            $table->unsignedInteger('dropped_lines')->default(0);
            $table->unsignedBigInteger('dropped_bytes')->default(0);
            $table->timestampTz('cap_noticed_at')->nullable();
            $table->timestampsTz();

            $table->unique(['project_id', 'day']);
            // pilot:prune-logs deletes old days.
            $table->index('day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_runtime_log_days');
    }
};
