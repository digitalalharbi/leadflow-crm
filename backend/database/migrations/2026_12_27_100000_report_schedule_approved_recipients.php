<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Members of the workspace receive a scheduled report; anybody outside it only after a person in the workspace has
 * approved that address. The approved addresses are kept on the schedule (a subset of its recipients).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('report_schedules', fn (Blueprint $table) => $table->json('approved_recipients')->nullable());
    }

    public function down(): void
    {
        Schema::table('report_schedules', fn (Blueprint $table) => $table->dropColumn('approved_recipients'));
    }
};
