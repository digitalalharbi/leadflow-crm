<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Which campaign wrote a message, so a campaign can report what became of its own emails. Additive and empty for every older message. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_messages', function (Blueprint $table) {
            $table->unsignedBigInteger('message_campaign_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('lead_messages', function (Blueprint $table) {
            $table->dropColumn('message_campaign_id');
        });
    }
};
