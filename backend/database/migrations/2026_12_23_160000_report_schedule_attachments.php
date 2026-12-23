<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A schedule may attach the figures as a file (csv or xlsx). The file is never stored: the delivery keeps only a
 * pointer (which report, which format) and the file is built at send time, inside its own workspace.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('report_schedules', fn (Blueprint $table) => $table->string('attach', 4)->nullable());
        Schema::table('email_deliveries', fn (Blueprint $table) => $table->json('attachment')->nullable());
    }

    public function down(): void
    {
        Schema::table('report_schedules', fn (Blueprint $table) => $table->dropColumn('attach'));
        Schema::table('email_deliveries', fn (Blueprint $table) => $table->dropColumn('attachment'));
    }
};
