<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A rule can be an agent that works on a timetable rather than on an event. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_rules', function (Blueprint $table) {
            // {frequency: hourly|daily|weekly, hour, weekday, repeat_after_days}
            $table->jsonb('schedule')->nullable();
            $table->timestamp('schedule_ran_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('automation_rules', function (Blueprint $table) {
            $table->dropColumn(['schedule', 'schedule_ran_at']);
        });
    }
};
