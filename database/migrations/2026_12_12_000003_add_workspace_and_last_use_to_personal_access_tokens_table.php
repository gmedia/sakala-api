<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Personal access tokens (api #130):
 *
 * - `workspace_id`: the one workspace a token opens. Nullable in the schema
 *   so the migration needs no backfill, but a token without one is refused
 *   at authentication (ApiTokenAuthentication); no code issues tokens before
 *   this migration. Deleting the workspace deletes its tokens.
 * - `last_used_ip`, `last_used_user_agent`: the latest use only, overwritten,
 *   written with `last_used_at` at most once a minute (RecordApiTokenUse).
 * - Index `(workspace_id, tokenable_type, tokenable_id)`: the cascade from a
 *   workspace, and deleting one member's tokens of a workspace when the
 *   membership ends. The morph index already serves "tokens of a user".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->foreignUuid('workspace_id')->nullable()->after('tokenable_id')->constrained('workspaces')->cascadeOnDelete();
            $table->string('last_used_ip', 45)->nullable()->after('last_used_at');
            $table->string('last_used_user_agent', 255)->nullable()->after('last_used_ip');
            $table->index(['workspace_id', 'tokenable_type', 'tokenable_id']);
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->dropIndex(['workspace_id', 'tokenable_type', 'tokenable_id']);
            $table->dropConstrainedForeignId('workspace_id');
            $table->dropColumn(['last_used_ip', 'last_used_user_agent']);
        });
    }
};
