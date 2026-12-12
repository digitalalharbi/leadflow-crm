<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A saved email keeps how it looks (accent, heading, button) beside its words, and an email can wait for its time.
 *
 * The message takes its own copy of the look when it is written, so editing a template afterwards never changes
 * an email that is waiting to go.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('message_templates', function (Blueprint $table) {
            $table->jsonb('design')->nullable();
        });

        Schema::table('lead_messages', function (Blueprint $table) {
            $table->jsonb('design')->nullable();
            $table->timestampTz('scheduled_for')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('message_templates', fn (Blueprint $t) => $t->dropColumn('design'));
        Schema::table('lead_messages', fn (Blueprint $t) => $t->dropColumn(['design', 'scheduled_for']));
    }
};
