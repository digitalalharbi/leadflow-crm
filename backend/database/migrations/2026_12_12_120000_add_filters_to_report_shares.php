<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A shared report may cover fixed dates and chosen platforms, not only "the last N days of everything". */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('report_shares', fn (Blueprint $table) => $table->jsonb('filters')->nullable());
    }

    public function down(): void
    {
        Schema::table('report_shares', fn (Blueprint $table) => $table->dropColumn('filters'));
    }
};
