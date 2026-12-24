<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tracking links, second generation (lane D of the Lead-to-Revenue program). Additive only.
 *
 *  - a link says what kind of destination it is (WhatsApp, a landing page, a Mohtam form, an approved web address),
 *    carries the source its marketer DECLARED (never "verified" by saying so) and, for WhatsApp, the number, the
 *    opening message and a short non-sensitive reference;
 *  - every change to a link is written down in `tracking_link_revisions`; the events already recorded keep what the
 *    link said when they happened;
 *  - web destinations are allow-listed per workspace in `tracking_approved_hosts`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tracking_links', function (Blueprint $table) {
            // whatsapp · landing_page · form · web. Null on a link made before this: it keeps working as it always did.
            $table->string('destination_type', 16)->nullable()->after('mode');
            // What the marketer said this link is for: {platform, account, campaign, adset, ad, declared_by, declared_at}.
            $table->jsonb('link_source')->nullable()->after('destination_type');
            $table->string('wa_number', 20)->nullable();
            $table->string('wa_text', 300)->nullable();
            // A short random code the opening message carries ("Ref: ABC123"). Says nothing about the person or the campaign.
            $table->string('wa_ref', 12)->nullable();
            // How many times the link has been edited: stamped on each click so a count can be read against the version that earned it.
            $table->unsignedInteger('revision')->default(0);

            $table->unique(['tenant_id', 'wa_ref']);
        });

        Schema::create('tracking_link_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tracking_link_id')->constrained('tracking_links')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('revision');
            // created · destination_changed · paused · resumed · source_changed · renamed · updated
            $table->string('action', 24);
            $table->jsonb('changes');
            $table->string('reason', 200)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'tracking_link_id', 'id']);
        });

        Schema::create('tracking_approved_hosts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('host', 190);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'host']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tracking_approved_hosts');
        Schema::dropIfExists('tracking_link_revisions');

        Schema::table('tracking_links', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'wa_ref']);
            $table->dropColumn(['destination_type', 'link_source', 'wa_number', 'wa_text', 'wa_ref', 'revision']);
        });
    }
};
