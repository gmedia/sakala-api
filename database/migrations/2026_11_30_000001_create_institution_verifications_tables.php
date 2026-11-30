<?php

declare(strict_types=1);

use App\Enums\WorkspaceType;
use App\Models\Workspace;
use App\Services\Runtime\PilotRuntimeLimitService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Campus email verification (ADR-025).
 *
 * - `institution_verifications`: one row per claim of a campus address by an
 *   account. Partial unique indexes keep an address active on one account,
 *   one active claim per account, and one pending claim per account, so two
 *   confirmations at the same moment cannot both win.
 * - `institution_domains`: names and blocks per host suffix, kept by admins.
 * - `limit_profiles.automatic_grant`: marks the profile the API attaches on
 *   its own (unique).
 * - `workspaces.limit_profile_source`: who attached the profile. Every
 *   profile attached before this migration was an admin's.
 * - The five base fields of a profile become nullable: null follows the
 *   default of the workspace type, like every other field.
 */
return new class extends Migration
{
    private const ACTIVE = "('verified', 'grace')";

    private const BASE_FIELDS = ['max_projects', 'max_active_containers', 'max_active_deployments', 'max_memory_mb', 'max_cpu_millis'];

    public function up(): void
    {
        $this->limitLockWaits();

        Schema::create('institution_domains', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // A host or host suffix, lowercase ASCII: `kampus.ac.id`, `alumni.kampus.ac.id`.
            $table->string('domain', 253)->unique();
            $table->string('name', 150)->nullable();
            $table->timestampTz('blocked_at')->nullable();
            $table->string('blocked_reason', 500)->nullable();
            $table->timestampsTz();
        });

        Schema::create('institution_verifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 32);
            $table->string('status', 16);
            // Cleared when the claim ends (expired, released, revoked).
            $table->string('email', 254)->nullable();
            $table->string('canonical_email', 254)->nullable();
            // The registrable domain under the allowed suffix: `kampus.ac.id`.
            $table->string('institution_domain', 253);
            $table->string('code_hash', 64)->nullable();
            $table->timestampTz('code_expires_at')->nullable();
            $table->unsignedSmallInteger('code_attempts')->default(0);
            $table->timestampTz('code_sent_at')->nullable();
            $table->timestampTz('verified_at')->nullable();
            $table->timestampTz('verified_until')->nullable();
            $table->timestampTz('grace_ends_at')->nullable();
            $table->timestampTz('ended_at')->nullable();
            $table->string('revoked_reason', 500)->nullable();
            // HMAC-SHA256 (APP_KEY) of the canonical address of a revoked claim: the
            // account cannot claim that address again until an admin lifts it
            // (`reclaim_allowed_at`). Never the address itself.
            $table->string('revoked_email_hash', 64)->nullable();
            $table->timestampTz('reclaim_allowed_at')->nullable();
            // Confirmed while the account already held an active claim (renewal or
            // change of address); left out of the new-verifications count.
            $table->boolean('is_renewal')->default(false);
            $table->timestampTz('reminded_30_days_at')->nullable();
            $table->timestampTz('reminded_7_days_at')->nullable();
            $table->timestampsTz();

            // The account's claims, newest first (status endpoint, export).
            $table->index(['user_id', 'created_at']);
            // The sweep: verified claims by end date, grace claims by grace end.
            $table->index(['status', 'verified_until']);
            $table->index(['status', 'grace_ends_at']);
            // New verifications per institution, and the admin filter.
            $table->index(['institution_domain', 'verified_at']);
        });

        DB::statement('CREATE UNIQUE INDEX institution_verifications_active_email_unique
             ON institution_verifications (canonical_email)
             WHERE status IN '.self::ACTIVE);
        DB::statement('CREATE UNIQUE INDEX institution_verifications_active_user_unique
             ON institution_verifications (user_id)
             WHERE status IN '.self::ACTIVE);
        DB::statement("CREATE UNIQUE INDEX institution_verifications_pending_user_unique
             ON institution_verifications (user_id)
             WHERE status = 'pending'");

        Schema::table('limit_profiles', function (Blueprint $table): void {
            $table->string('automatic_grant', 32)->nullable()->unique()->after('name');

            foreach (self::BASE_FIELDS as $field) {
                $table->unsignedInteger($field)->nullable()->change();
            }
        });

        Schema::table('workspaces', function (Blueprint $table): void {
            $table->string('limit_profile_source', 16)->nullable()->after('limit_profile_id');
        });

        DB::table('workspaces')->whereNotNull('limit_profile_id')->update(['limit_profile_source' => 'admin']);
    }

    public function down(): void
    {
        $this->limitLockWaits();

        // A profile only a verification attached goes with the feature.
        DB::table('workspaces')->where('limit_profile_source', 'institution')->update(['limit_profile_id' => null]);

        Schema::table('workspaces', function (Blueprint $table): void {
            $table->dropColumn('limit_profile_source');
        });

        // A null base field followed the default of the workspace type; the campus
        // profile, the only one with nulls, is on personal workspaces, so write
        // back the personal defaults from the same place that computed them.
        $defaults = app(PilotRuntimeLimitService::class)->limitsFor(new Workspace(['type' => WorkspaceType::Personal]));

        foreach (self::BASE_FIELDS as $field) {
            DB::table('limit_profiles')->whereNull($field)->update([$field => max(1, $defaults->{$field})]);
        }

        Schema::table('limit_profiles', function (Blueprint $table): void {
            $table->dropUnique(['automatic_grant']);
            $table->dropColumn('automatic_grant');

            foreach (self::BASE_FIELDS as $field) {
                $table->unsignedInteger($field)->nullable(false)->change();
            }
        });

        DB::statement('DROP INDEX IF EXISTS institution_verifications_pending_user_unique');
        DB::statement('DROP INDEX IF EXISTS institution_verifications_active_user_unique');
        DB::statement('DROP INDEX IF EXISTS institution_verifications_active_email_unique');
        Schema::dropIfExists('institution_verifications');
        Schema::dropIfExists('institution_domains');
    }

    /**
     * On PostgreSQL, gives up after 5 seconds instead of queueing every
     * request behind a long transaction on limit_profiles or workspaces.
     * Laravel runs a PostgreSQL migration in a transaction, so SET LOCAL ends
     * with it.
     */
    private function limitLockWaits(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }
    }
};
