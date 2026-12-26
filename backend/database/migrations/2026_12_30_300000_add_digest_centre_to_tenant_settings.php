<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The summaries centre: one workspace-level setting for the daily, weekly and monthly summaries (which are on, when,
 * in which time zone, for which roles, how much detail). Additive and nullable: a workspace that never opens the centre
 * keeps sending exactly what it sent before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->jsonb('digest_centre')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->dropColumn('digest_centre');
        });
    }
};
