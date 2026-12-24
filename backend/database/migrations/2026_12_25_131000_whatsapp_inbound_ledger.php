<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every message a customer ACTUALLY sent us on WhatsApp, once.
 *
 * Link clicks, outbound messages, delivery statuses and template sends are not in here and never can be: the only writer is the
 * inbound path. A row says who sent it (a salted hash, never the number), whether it opened a new conversation, and which link
 * it can be tied to — with the evidence for that tie, or `unattributed` when there is none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_inbound_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('integration_id')->nullable()->constrained()->nullOnDelete();
            // cloud · wsla · fake. A fake row is test data and is labelled so everywhere it is shown.
            $table->string('provider', 16);
            $table->string('provider_message_id', 190);
            $table->string('sender_key', 64);
            // The first message after at least a day of silence from that sender opens a conversation (the 24-hour service window).
            $table->boolean('opens_conversation')->default(false);
            $table->string('message_type', 24)->default('text');

            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('lead_created')->default(false);
            $table->foreignId('tracking_link_id')->nullable()->constrained('tracking_links')->nullOnDelete();
            // verified (evidence in the message or from the provider) · inferred (said so explicitly) · unattributed
            $table->string('attribution_status', 14)->default('unattributed');
            // message_ref · page_ref · provider_referral · none
            $table->string('attribution_basis', 20)->default('none');
            $table->string('reference', 12)->nullable();
            // What the provider's own referral said (source type and id), kept small; never the person.
            $table->jsonb('referral')->nullable();

            $table->boolean('is_test')->default(false);
            $table->timestamp('received_at');
            $table->timestamp('created_at')->useCurrent();

            // The same provider message twice is one message.
            $table->unique(['tenant_id', 'provider', 'provider_message_id'], 'wa_inbound_dedupe');
            $table->index(['tenant_id', 'received_at']);
            $table->index(['tenant_id', 'tracking_link_id']);
            $table->index(['tenant_id', 'sender_key', 'received_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_inbound_messages');
    }
};
