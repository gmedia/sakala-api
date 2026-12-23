<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Appeals against a suspension are abuse reports with source `appeal` (docs/ABUSE.md). */
return new class extends Migration
{
    public function up(): void
    {
        $this->changeColumns(static function (Blueprint $table): void {
            $table->foreignId('appellant_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('appeal_decision', 16)->nullable();
            $table->index('appellant_id');
        });

        // One open appeal per suspension, whoever sends one at the same moment.
        DB::statement("CREATE UNIQUE INDEX abuse_reports_open_appeal_unique
             ON abuse_reports (project_control_request_id)
             WHERE status IN ('new', 'triaging') AND source = 'appeal'");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS abuse_reports_open_appeal_unique');

        // The code before this migration does not know the source and could not show the queue.
        DB::table('abuse_reports')->where('source', 'appeal')->delete();

        $this->changeColumns(static function (Blueprint $table): void {
            $table->dropForeign(['appellant_id']);
            $table->dropIndex(['appellant_id']);
            $table->dropColumn(['appellant_id', 'appeal_decision']);
        });
    }

    /**
     * SQLite rebuilds the table for a foreign key and brings its indexes back
     * without their WHERE, so the partial index of the first migration is made
     * again around the change.
     */
    private function changeColumns(Closure $change): void
    {
        DB::statement('DROP INDEX IF EXISTS abuse_reports_open_detector_unique');
        Schema::table('abuse_reports', $change);
        DB::statement("CREATE UNIQUE INDEX abuse_reports_open_detector_unique
             ON abuse_reports (project_id, source, category)
             WHERE status IN ('new', 'triaging') AND source IN ('detector_egress', 'detector_cpu')");
    }
};
