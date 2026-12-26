<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Observed presence, repeat hand-over and capacity by urgency and team. Additive only: every new column is
 * nullable or has a default that keeps today's behaviour, so nothing changes for a workspace until it opts in.
 *
 * - users.last_seen_at     when the person's session last made a request (observed, not typed like away_until)
 * - users.team             a free label a manager gives; a team can have its own ceiling
 * - tenant_settings.presence_idle_minutes   null = presence is not enforced (today's behaviour)
 * - tenant_settings.sla_reassign_max        how many automatic hand-overs a silent lead gets; 1 = today's behaviour
 * - tenant_settings.urgent_load_weight      what a hot or priority open lead counts as in load and cap; 1 = a lead is a lead
 * - tenant_settings.team_capacity           {"team name": ceiling of weighted open leads}; null = no team ceiling
 * - leads.sla_reassign_count                hand-overs so far; backfilled from the single timestamp that existed
 *
 * Rollback drops the new columns only; no existing column or row is changed, and nothing is deleted from any
 * existing data (the backfill only writes the new column).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestampTz('last_seen_at')->nullable();
            $table->string('team', 60)->nullable();
        });

        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('presence_idle_minutes')->nullable();
            $table->unsignedTinyInteger('sla_reassign_max')->default(1);
            $table->unsignedTinyInteger('urgent_load_weight')->default(1);
            $table->jsonb('team_capacity')->nullable();
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->unsignedTinyInteger('sla_reassign_count')->default(0);
        });

        DB::table('leads')->whereNotNull('sla_reassigned_at')->update(['sla_reassign_count' => 1]);
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn('sla_reassign_count');
        });

        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->dropColumn(['presence_idle_minutes', 'sla_reassign_max', 'urgent_load_weight', 'team_capacity']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['last_seen_at', 'team']);
        });
    }
};
