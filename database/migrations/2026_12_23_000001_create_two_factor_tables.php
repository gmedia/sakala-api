<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_two_factor', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            // Encrypted with APP_KEY; readable with APP_PREVIOUS_KEYS after a rotation.
            $table->text('secret');
            // Null while enrolment waits for its first code.
            $table->timestamp('confirmed_at')->nullable();
            // Only while pending. Indexed for the daily prune.
            $table->timestamp('pending_expires_at')->nullable()->index();
            // The newest TOTP time step already spent; a code must be newer.
            $table->unsignedBigInteger('last_used_step')->nullable();
            $table->timestamp('recovery_codes_generated_at')->nullable();
            $table->timestamps();
        });

        Schema::create('user_recovery_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->index()->constrained()->cascadeOnDelete();
            $table->string('code_hash');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::table('users', function (Blueprint $table): void {
            // A session carrying a lower number than its user has ended (SessionGeneration).
            $table->unsignedInteger('session_generation')->default(0);
        });
    }

    /**
     * Removes every second factor: accounts that had one sign in with their
     * password or provider alone afterwards.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('session_generation');
        });

        Schema::dropIfExists('user_recovery_codes');
        Schema::dropIfExists('user_two_factor');
    }
};
