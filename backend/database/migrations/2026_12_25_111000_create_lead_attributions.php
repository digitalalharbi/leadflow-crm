<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where a lead came from, as a history rather than a field.
 *
 * Append-only: a new row is written only when the answer changes, the previous one is closed (`superseded_at`) and stays.
 * `status` is verified (the platform's own ids), inferred (a link, a click id or a UTM someone wrote) or unattributed (with
 * a reason). The first documented touch and the credited (last eligible) touch are kept side by side, with the window used.
 *
 * Additive: leads keep their own first/last touch columns; nothing is rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_attributions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->boolean('is_current')->default(true);

            $table->string('status', 14);                   // verified · inferred · unattributed
            $table->string('basis', 16)->nullable();        // provider_ids · link · click_id · utm_claim
            $table->string('reason', 32)->nullable();       // why unattributed, or what limits an inferred one
            $table->string('model', 16)->default('last_eligible');
            $table->unsignedSmallInteger('window_days');
            $table->unsignedSmallInteger('touch_count')->default(0);

            // {kind, channel, at, in_window, intake_event_id, tracking_link_id, campaign_id, ad_id, ...}: ids, never contact details.
            $table->json('first_touch')->nullable();
            $table->json('credited_touch')->nullable();
            $table->string('channel', 32)->nullable();      // the credited touch's channel, for grouping
            $table->string('campaign_key', 191)->nullable(); // the credited touch's campaign (provider id, else UTM), for grouping

            $table->string('computed_by', 24)->default('system');   // system · backfill
            $table->uuid('run_id')->nullable();                      // one backfill run, so it can be undone
            $table->timestamp('computed_at');
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'lead_id', 'version']);
            $table->index(['tenant_id', 'status', 'is_current']);
            $table->index(['tenant_id', 'channel', 'is_current']);
            $table->index('run_id');
        });

        // One current answer per lead. A partial unique index is the guard against two writers.
        DB::statement('create unique index lead_attributions_current_unique on lead_attributions (lead_id) where is_current');
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_attributions');
    }
};
