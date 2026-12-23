<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How far `observed` may be off (docs/USAGE_METERING.md#waktu-container-job).
 * Nullable without a default: rows of closed days are never written again and
 * keep null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('usage_reconciliations', function (Blueprint $table): void {
            $table->decimal('observed_margin', 20, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('usage_reconciliations', function (Blueprint $table): void {
            $table->dropColumn('observed_margin');
        });
    }
};
