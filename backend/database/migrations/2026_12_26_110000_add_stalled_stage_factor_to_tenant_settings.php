<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // How many times the untouched limit a lead may stay in one stage before it counts as stalled; null = the product's 3.
        Schema::table('tenant_settings', fn (Blueprint $t) => $t->unsignedSmallInteger('stalled_stage_factor')->nullable());
    }

    public function down(): void
    {
        Schema::table('tenant_settings', fn (Blueprint $t) => $t->dropColumn('stalled_stage_factor'));
    }
};
