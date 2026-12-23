<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A rule may be given a ceiling on how many actions it carries out in a day.
 *
 * Null means no ceiling, which is what every existing rule keeps. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_rules', function (Blueprint $table) {
            $table->unsignedSmallInteger('daily_action_cap')->nullable()->after('stops_processing');
        });
    }

    public function down(): void
    {
        Schema::table('automation_rules', function (Blueprint $table) {
            $table->dropColumn('daily_action_cap');
        });
    }
};
