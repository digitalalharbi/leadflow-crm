<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Whether the person holding a link may download what they see (CSV or Excel). Off until the owner turns it on. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('report_shares', function (Blueprint $table) {
            $table->boolean('allow_download')->default(false);
            $table->unsignedInteger('download_count')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('report_shares', fn (Blueprint $table) => $table->dropColumn(['allow_download', 'download_count']));
    }
};
