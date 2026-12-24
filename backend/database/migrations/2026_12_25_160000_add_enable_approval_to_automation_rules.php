<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who looked at a rule, and what it said, before it was switched on over real leads.
 *
 * The hash is the rule's behaviour (trigger, conditions, actions, mode, schedule) at that moment: a rule edited
 * after its approval no longer matches it, and the next switch-on asks again. Additive; existing rules keep
 * running exactly as they do.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_rules', function (Blueprint $table) {
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('approved_hash', 64)->nullable();
            // How many open leads the preview said the rule would reach when it was approved.
            $table->unsignedInteger('approved_match_count')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('automation_rules', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['approved_at', 'approved_hash', 'approved_match_count']);
        });
    }
};
