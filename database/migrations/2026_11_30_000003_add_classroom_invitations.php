<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sakala Learn, class invitations from a CSV roster (ADR-026, slice A2).
 *
 * An invitation is an enrollment with status `invited`: the name and the
 * address from the CSV, the SHA-256 of the token mailed to that address, and
 * its expiry. Accepting it turns the same row `active`, so the teacher sees
 * which account took the CSV row. The address is lower-cased before it is
 * stored, and a partial unique index keeps one invited or active row per
 * address per class: importing the same file twice cannot double anything.
 *
 * Only new nullable columns and indexes on a table that is still small (the
 * feature is off in production), so the locks are short.
 */
return new class extends Migration
{
    private const EMAIL_INDEX = 'classroom_enrollments_invited_email_unique';

    public function up(): void
    {
        $this->limitLockWaits();

        Schema::table('classroom_enrollments', function (Blueprint $table): void {
            // From the CSV row; kept after acceptance so the teacher can match the account to the row.
            $table->string('invited_name', 120)->nullable();
            $table->string('invited_email', 254)->nullable();
            $table->string('invite_token_hash', 64)->nullable()->unique();
            $table->timestampTz('invite_expires_at')->nullable();
            // When the latest invitation email for this row was sent.
            $table->timestampTz('invited_at')->nullable();

            // classrooms:prune-invitations deletes invitations long expired.
            $table->index(['status', 'invite_expires_at']);
        });

        DB::statement('CREATE UNIQUE INDEX '.self::EMAIL_INDEX."
             ON classroom_enrollments (classroom_id, invited_email)
             WHERE invited_email IS NOT NULL AND status IN ('invited', 'active')");
    }

    public function down(): void
    {
        $this->limitLockWaits();

        // An `invited` row means nothing to the first slice, and a row that
        // came from a CSV would keep `source = csv`, a value the first slice
        // does not know, after its name and address were dropped. Refuse
        // instead of leaving either behind.
        $invited = DB::table('classroom_enrollments')->where('status', 'invited')->count();
        $fromCsv = DB::table('classroom_enrollments')->where('source', 'csv')->count();

        if ($invited > 0 || $fromCsv > 0) {
            throw new RuntimeException(sprintf(
                'Cannot roll back class invitations: %d invited enrollment(s) and %d enrollment(s) from a CSV roster still exist. Revoke the invitations (DELETE app/classrooms/{id}/invitations/{invitation}) and delete the classes those participants joined first (docs/LEARN.md).',
                $invited,
                $fromCsv,
            ));
        }

        DB::statement('DROP INDEX IF EXISTS '.self::EMAIL_INDEX);

        Schema::table('classroom_enrollments', function (Blueprint $table): void {
            $table->dropIndex(['status', 'invite_expires_at']);
            $table->dropUnique(['invite_token_hash']);
            $table->dropColumn(['invited_name', 'invited_email', 'invite_token_hash', 'invite_expires_at', 'invited_at']);
        });
    }

    /** See 2026_11_30_000002_create_classrooms_tables: give up after 5 seconds on PostgreSQL. */
    private function limitLockWaits(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }
    }
};
