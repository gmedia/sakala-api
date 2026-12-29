<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per account the campus invitation email concerns (ADR-025): it was
 * queued, it was sent, or the account objected to it. The primary key keeps
 * an account from being queued twice, and `sent_at`, set once right before
 * sending, keeps any job from mailing it twice.
 * It goes when the account goes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campus_invitations', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->timestampTz('queued_at')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('opted_out_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campus_invitations');
    }
};
