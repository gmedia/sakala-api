<?php

declare(strict_types=1);

use App\Enums\WorkspaceType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Whether search engines are asked to leave a project's site out (docs/API_CONVENTIONS.md#mesin-pencari). A constant default, so no table rewrite. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->boolean('search_hidden')->default(false);
        });

        // Class seats start hidden, the ones that already exist too. Their
        // nodes learn it with the next command that writes the route, or from
        // projects:resend-search-hidden once the agents are upgraded.
        DB::table('projects')
            ->whereIn('workspace_id', DB::table('workspaces')->select('id')->where('type', WorkspaceType::ClassSeat->value))
            ->update(['search_hidden' => true]);
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn('search_hidden');
        });
    }
};
