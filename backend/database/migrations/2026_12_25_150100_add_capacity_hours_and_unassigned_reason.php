<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Distribution by capacity and working hours, and a visible unassigned queue (lane F, Lead-to-Revenue §7.أ).
 *
 * users.max_open_leads        a person's ceiling of open leads; empty means no ceiling (every workspace starts there)
 * users.work_days / work_*    a person's own working days and hours, overriding the workspace's; empty means "the
 *                             workspace's hours", so nothing changes until somebody says otherwise
 * leads.unassigned_reason     why distribution left a lead with nobody (manual workspace, nobody on the project,
 *                             everyone at capacity, nobody available) — so the queue says what to fix
 * leads.unassigned_escalated_at  the managers were told, once
 *
 * Additive and nullable: a release that is rolled back keeps working on the old columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedSmallInteger('max_open_leads')->nullable();
            $table->json('work_days')->nullable();
            $table->string('work_starts_at', 5)->nullable();
            $table->string('work_ends_at', 5)->nullable();
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->string('unassigned_reason', 32)->nullable();
            $table->timestamp('unassigned_escalated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('leads', fn (Blueprint $table) => $table->dropColumn(['unassigned_reason', 'unassigned_escalated_at']));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['max_open_leads', 'work_days', 'work_starts_at', 'work_ends_at']));
    }
};
