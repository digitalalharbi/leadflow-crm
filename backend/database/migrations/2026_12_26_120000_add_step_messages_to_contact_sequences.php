<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A different wording for each attempt of the follow-up sequence: attempt 1 may greet, attempt 3 may say it is the
 * last try. A list by attempt number; a blank or missing entry falls back to the sequence's general wording, then to
 * the product's own. Additive and nullable; nothing is sent from here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contact_sequences', function (Blueprint $table) {
            $table->jsonb('step_messages')->nullable()->after('opt_out_footer');
        });
    }

    public function down(): void
    {
        Schema::table('contact_sequences', function (Blueprint $table) {
            $table->dropColumn('step_messages');
        });
    }
};
