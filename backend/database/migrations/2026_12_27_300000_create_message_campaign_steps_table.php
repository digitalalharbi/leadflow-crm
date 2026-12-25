<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Follow-up steps of an email campaign: "if they have not answered after N hours, write to them again with this
 * template". A step never sends. When it falls due it writes a DRAFT campaign, and that draft waits for a person's
 * approval of its audience like any other campaign. Additive: nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_campaign_steps', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('message_campaign_id')->constrained('message_campaigns')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->foreignId('message_template_id')->constrained('message_templates')->cascadeOnDelete();
            $table->unsignedSmallInteger('delay_hours');
            // The draft this step wrote; null while it waits. `drafted_at` set with no campaign means "nobody left to write to".
            $table->foreignId('follow_up_campaign_id')->nullable()->constrained('message_campaigns')->nullOnDelete();
            $table->timestamp('drafted_at')->nullable();
            $table->timestamps();

            $table->unique(['message_campaign_id', 'position']);
            $table->index(['tenant_id', 'drafted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_campaign_steps');
    }
};
