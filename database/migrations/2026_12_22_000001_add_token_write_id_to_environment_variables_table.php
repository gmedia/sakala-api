<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which token write a variable's value comes from: a new random ID each time
 * a personal access token writes the value, whatever the value is
 * (TokenVariableWrites). A deployment records the IDs it was created with, so
 * a token learns that something was written since, and never whether the
 * value equals the deployed one. Null until a token writes it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('environment_variables', function (Blueprint $table): void {
            $table->uuid('token_write_id')->nullable()->after('is_secret');
        });
    }

    public function down(): void
    {
        Schema::table('environment_variables', function (Blueprint $table): void {
            $table->dropColumn('token_write_id');
        });
    }
};
