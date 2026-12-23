<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When a team started to require two-factor authentication of its members (docs/AUTHENTICATION.md, Wajib di tim). A nullable column only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table): void {
            // Null: not required. Only ever set on a team. Who turned it on is in the audit trail.
            $table->timestampTz('two_factor_required_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table): void {
            $table->dropColumn('two_factor_required_at');
        });
    }
};
