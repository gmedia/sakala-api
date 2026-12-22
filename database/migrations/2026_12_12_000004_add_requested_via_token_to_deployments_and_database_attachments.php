<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which personal access token asked for a deployment, or for the deployment
 * that follows a database becoming ready (api #130, PR C). Work that runs
 * later as the requester read again from the database (ApiTokenOrigin) runs
 * as that token again: bound to its workspace, never with admin powers.
 *
 * No foreign key on purpose: tokens are hard deleted, and ON DELETE SET NULL
 * would turn a revoked token's pending work back into a session request with
 * the admin bypass. The ID stays, and a token that no longer exists reaches
 * nothing. Never read by a query path, so no index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            $table->unsignedBigInteger('requested_via_token_id')->nullable()->after('requested_by');
        });

        Schema::table('database_attachments', function (Blueprint $table): void {
            $table->unsignedBigInteger('deploy_requested_via_token_id')->nullable()->after('deploy_requested_by');
        });
    }

    public function down(): void
    {
        Schema::table('database_attachments', function (Blueprint $table): void {
            $table->dropColumn('deploy_requested_via_token_id');
        });

        Schema::table('deployments', function (Blueprint $table): void {
            $table->dropColumn('requested_via_token_id');
        });
    }
};
