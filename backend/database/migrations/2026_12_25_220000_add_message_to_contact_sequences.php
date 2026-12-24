<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The wording a rep may send on WhatsApp at each attempt, and the opt-out line that always ends it.
 * Both are nullable: null means the product's own Saudi wording. Additive; nothing is sent from here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contact_sequences', function (Blueprint $table) {
            $table->text('message_template')->nullable()->after('max_missed');
            $table->string('opt_out_footer', 160)->nullable()->after('message_template');
        });
    }

    public function down(): void
    {
        Schema::table('contact_sequences', function (Blueprint $table) {
            $table->dropColumn(['message_template', 'opt_out_footer']);
        });
    }
};
