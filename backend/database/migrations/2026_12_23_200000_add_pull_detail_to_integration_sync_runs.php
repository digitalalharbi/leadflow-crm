<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What a pull did beyond "new / repeated / failed": rows it read again and corrected, rows already taken, pages walked, how far back it looked. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('integration_sync_runs', function (Blueprint $table) {
            $table->unsignedInteger('updated')->default(0)->after('duplicates');
            $table->unsignedInteger('skipped')->default(0)->after('updated');
            $table->unsignedSmallInteger('pages')->default(0)->after('skipped');
            $table->timestamp('window_from')->nullable()->after('pages');
        });
    }

    public function down(): void
    {
        Schema::table('integration_sync_runs', function (Blueprint $table) {
            $table->dropColumn(['updated', 'skipped', 'pages', 'window_from']);
        });
    }
};
