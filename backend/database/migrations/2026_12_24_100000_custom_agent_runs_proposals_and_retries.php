<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An agent's run log can show, and let a person decide, the proposals that run filed; and a scheduled run that
 * failed is tried again on a short clock before anybody is bothered. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('custom_agent_runs', function (Blueprint $table) {
            // Internal ids of the action proposals this run filed (or found already filed today). Resolved under the tenant scope.
            $table->jsonb('proposal_ids')->nullable();
        });

        Schema::table('custom_agents', function (Blueprint $table) {
            $table->unsignedSmallInteger('retry_count')->default(0);
            $table->timestamp('retry_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('custom_agents', fn (Blueprint $table) => $table->dropColumn(['retry_count', 'retry_at']));
        Schema::table('custom_agent_runs', fn (Blueprint $table) => $table->dropColumn('proposal_ids'));
    }
};
