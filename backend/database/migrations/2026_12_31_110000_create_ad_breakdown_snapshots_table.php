<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a platform says about where and how a campaign's delivery went: country, placement, device, video.
 *
 * Additive. `metric_snapshots` keeps the daily totals and is not touched. A figure a platform does not report is NULL,
 * never 0, so the screen shows a dash: "no video data" and "0 views" are different facts. Video reach and frequency
 * per ad live with the ad's own metrics, not here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_breakdown_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ad_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained()->nullOnDelete();
            $table->string('platform', 32);
            // The platform's own campaign id; '' for a figure only available for the whole account.
            $table->string('campaign_external_id', 128)->default('');
            $table->date('date');
            // geo | placement | device | video
            $table->string('dimension', 16);
            $table->string('dimension_value', 160);
            $table->bigInteger('spend_minor')->nullable();
            $table->bigInteger('impressions')->nullable();
            $table->bigInteger('clicks')->nullable();
            $table->bigInteger('leads')->nullable();
            $table->bigInteger('video_views')->nullable();
            $table->bigInteger('video_completed')->nullable();
            $table->string('currency', 3)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'ad_account_id', 'campaign_external_id', 'date', 'dimension', 'dimension_value'], 'ad_breakdown_unique');
            $table->index(['tenant_id', 'campaign_id', 'dimension', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_breakdown_snapshots');
    }
};
