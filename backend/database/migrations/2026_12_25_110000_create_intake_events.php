<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The intake ledger: one row per thing that arrived, whether or not it became a lead.
 *
 * `lead_source_events` only exists for an event that found a lead; this is the record underneath it, so an
 * event that could not be filed (no project, a rejected phone, a form nobody mapped) is kept in a list that
 * does not disappear, and a provider retrying the same event is one row seen several times.
 *
 * Additive: nothing is dropped, renamed or rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intake_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('lead_source_event_id')->nullable()->constrained('lead_source_events')->nullOnDelete();
            $table->foreignId('integration_id')->nullable()->constrained('integrations')->nullOnDelete();
            // The marketer's link, as an internal id only: the public token never travels with the event.
            $table->foreignId('tracking_link_id')->nullable()->constrained('tracking_links')->nullOnDelete();

            $table->string('channel', 32);              // meta · tiktok · snapchat · google_ads · linkedin · x · landing_page · whatsapp · google_sheets · webhook · csv_import · manual · other
            $table->string('provider', 32);             // the integration provider that delivered it
            $table->string('event_type', 32);           // lead_form · landing_submit · sheet_row · import_row · webhook · whatsapp_message · manual

            // What the platform called things. Opaque strings: never parsed, never joined to another tenant's rows.
            $table->string('external_event_id', 191)->nullable();
            $table->string('external_account_id', 191)->nullable();
            $table->string('external_campaign_id', 191)->nullable();
            $table->string('external_adset_id', 191)->nullable();
            $table->string('external_ad_id', 191)->nullable();
            $table->string('external_form_id', 191)->nullable();

            // Channel + type + the provider's id, inside the tenant. Null when the source gave no id: then every arrival is its own row.
            $table->string('dedupe_key', 255)->nullable();
            $table->unsignedInteger('seen_count')->default(1);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');

            $table->timestamp('occurred_at');           // when it really happened (an imported enquiry is dated then)
            $table->timestamp('received_at');           // when we got it

            $table->string('utm_source', 255)->nullable();
            $table->string('utm_medium', 255)->nullable();
            $table->string('utm_campaign', 255)->nullable();
            $table->string('utm_term', 255)->nullable();
            $table->string('utm_content', 255)->nullable();
            $table->string('click_id', 512)->nullable();
            $table->json('click_ids')->nullable();      // platform => id, the closed list in ClickIds
            $table->text('referrer')->nullable();

            // How good the evidence is, and what it was made of: provider > link > click > utm > none.
            $table->string('evidence_level', 12)->default('none');
            $table->json('evidence')->nullable();

            // accepted · re_engaged · rejected · unmapped · pending · failed
            $table->string('outcome', 16)->default('pending');
            $table->string('outcome_reason', 255)->nullable();

            // Bounded, with secrets, phones and emails masked. Dropped on `retention_until`; the row stays.
            $table->jsonb('payload')->nullable();
            $table->timestamp('payload_purged_at')->nullable();
            $table->timestamp('retention_until')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'dedupe_key'], 'intake_events_tenant_dedupe_unique');
            $table->index(['tenant_id', 'received_at']);
            $table->index(['tenant_id', 'project_id', 'received_at']);
            $table->index(['tenant_id', 'outcome', 'received_at']);
            $table->index(['tenant_id', 'lead_id']);
            $table->index(['tenant_id', 'channel', 'received_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_events');
    }
};
