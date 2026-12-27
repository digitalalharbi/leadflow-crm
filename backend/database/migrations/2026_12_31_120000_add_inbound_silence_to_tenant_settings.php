<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The owner's own "silent after N hours" for the two inbound channels. Null means: measure it from the channel's own rate. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('whatsapp_silent_after_hours')->nullable();
            $table->unsignedSmallInteger('email_silent_after_hours')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->dropColumn(['whatsapp_silent_after_hours', 'email_silent_after_hours']);
        });
    }
};
