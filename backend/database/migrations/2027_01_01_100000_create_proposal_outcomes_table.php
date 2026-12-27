<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a carried-out proposal did to the leads it was about: whole counts before it ran and, after a window that can be
 * set, the same counts after. Additive: one new table, nothing existing changes. A reading that has not happened yet is
 * NULL, never zero.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proposal_outcomes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('action_proposal_id')->constrained('action_proposals')->cascadeOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained('campaigns')->nullOnDelete();
            $table->string('status', 20);
            $table->unsignedSmallInteger('window_days');
            $table->date('before_from');
            $table->date('before_to');
            $table->unsignedInteger('before_leads');
            $table->unsignedInteger('before_qualified');
            $table->date('after_from');
            $table->date('after_to');
            $table->timestamp('measure_at');
            $table->timestamp('measured_at')->nullable();
            $table->unsignedInteger('after_leads')->nullable();
            $table->unsignedInteger('after_qualified')->nullable();
            $table->timestamps();

            $table->unique('action_proposal_id');
            $table->index(['tenant_id', 'measured_at', 'measure_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proposal_outcomes');
    }
};
