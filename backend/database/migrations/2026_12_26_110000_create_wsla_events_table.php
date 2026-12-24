<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the WSLA pipeline did with each NORMALIZED event: the idempotency record, scoped to the integration that received it,
 * and the "needs assignment" list for a customer message that fits more than one opportunity.
 *
 * Nothing here is raw provider JSON (that is the scrubbed, short-lived capture in whatsapp_events). A row exists only for an event a
 * registered parser understood, so while no parser is registered this table stays empty by design.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wsla_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('integration_id')->constrained()->cascadeOnDelete();
            // incoming_message · status_event · outgoing_echo
            $table->string('kind', 20);
            // The provider's own message id (status events: id + state), the key a repeat is recognised by.
            $table->string('dedupe_key', 190);
            $table->string('provider_message_id', 190)->nullable();
            // processed · needs_assignment · resolved · unmatched · echo · test · status_applied
            $table->string('outcome', 20);
            $table->string('reason', 40)->nullable();
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->string('sender_key', 64)->nullable();
            $table->string('message_type', 24)->nullable();
            $table->string('message_status', 12)->nullable();
            // Kept only while the message waits for a person to place it; cleared the moment it is placed.
            $table->text('body')->nullable();
            $table->jsonb('candidate_lead_ids')->nullable();
            $table->boolean('is_test')->default(false);
            $table->timestamp('occurred_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            // One provider event is one row PER INTEGRATION: the same id arriving on another workspace's address is another event.
            $table->unique(['tenant_id', 'integration_id', 'kind', 'dedupe_key'], 'wsla_events_dedupe');
            $table->index(['tenant_id', 'outcome', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wsla_events');
    }
};
