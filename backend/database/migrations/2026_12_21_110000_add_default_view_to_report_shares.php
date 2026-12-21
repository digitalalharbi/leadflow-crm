<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** How a report opens for a reader: as a page (the default) or one section at a time as slides. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('report_shares', fn (Blueprint $table) => $table->string('default_view', 10)->nullable());
    }

    public function down(): void
    {
        Schema::table('report_shares', fn (Blueprint $table) => $table->dropColumn('default_view'));
    }
};
