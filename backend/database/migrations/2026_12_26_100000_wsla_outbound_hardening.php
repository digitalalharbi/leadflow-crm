<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What an outbound WhatsApp message needs to be sent exactly once and traced afterwards.
 *
 * - `integration_id`: the connection that sent it. A status question, a retry or a review afterwards goes to that
 *   connection and no other, never to whichever one the workspace holds today.
 * - `idempotency_key` / `log_reference`: the same intention enqueued twice is one row; the reference is what a person
 *   and a provider ticket can quote.
 * - `claimed_at`: written before the provider is called. A worker that dies after the call leaves it set, and that is
 *   how an unknown outcome is found instead of a message being sent again.
 * - `unknown_outcome_at`: the provider may have accepted it. Never retried automatically, never moved to another channel.
 * - `message_templates.provider_*`: what the provider said when asked to validate the template name and language.
 * - `whatsapp_manual_reviews`: one row per message whose outcome could not be proven, for a person to settle.
 *
 * Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_messages', function (Blueprint $table) {
            $table->unsignedBigInteger('integration_id')->nullable()->after('provider');
            $table->string('idempotency_key', 120)->nullable();
            $table->string('log_reference', 32)->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('unknown_outcome_at')->nullable();
            $table->index(['tenant_id', 'integration_id'], 'lead_messages_integration_idx');
            $table->index('log_reference', 'lead_messages_log_ref_idx');
        });

        // Partial: older messages and ordinary rep sends have no key and never collide.
        DB::statement('CREATE UNIQUE INDEX lead_messages_idempotency_unique ON lead_messages (tenant_id, idempotency_key) WHERE idempotency_key IS NOT NULL');
        DB::statement('CREATE INDEX lead_messages_stale_claim_idx ON lead_messages (claimed_at) WHERE claimed_at IS NOT NULL');

        Schema::table('message_templates', function (Blueprint $table) {
            // validated · invalid · unproven (the provider answered, in a shape that does not say yes or no)
            $table->string('provider_validation', 16)->nullable();
            $table->string('provider_validated_key', 190)->nullable();
            $table->timestamp('provider_validated_at')->nullable();
        });

        Schema::create('whatsapp_manual_reviews', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_message_id')->constrained('lead_messages')->cascadeOnDelete();
            $table->unsignedBigInteger('integration_id')->nullable();
            $table->string('log_reference', 32)->nullable();
            // unknown_outcome (the call may have gone through) · stale_claim (a worker stopped between claiming and answering)
            $table->string('reason', 24);
            // open · resolved_sent · resolved_not_sent
            $table->string('status', 20)->default('open');
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->unique('lead_message_id');
            $table->index(['tenant_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_manual_reviews');

        Schema::table('message_templates', function (Blueprint $table) {
            $table->dropColumn(['provider_validation', 'provider_validated_key', 'provider_validated_at']);
        });

        DB::statement('DROP INDEX IF EXISTS lead_messages_stale_claim_idx');
        DB::statement('DROP INDEX IF EXISTS lead_messages_idempotency_unique');

        Schema::table('lead_messages', function (Blueprint $table) {
            $table->dropIndex('lead_messages_integration_idx');
            $table->dropIndex('lead_messages_log_ref_idx');
            $table->dropColumn(['integration_id', 'idempotency_key', 'log_reference', 'claimed_at', 'unknown_outcome_at']);
        });
    }
};
