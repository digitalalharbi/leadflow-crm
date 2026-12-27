<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reach, frequency and video watching, as the ad platform reports them for one day, one row.
 *
 * Additive and non-destructive: every column is nullable and nothing is back-filled, because "the platform did not report
 * it" is not "zero". Reach and frequency are the platform's own distinct-people figures for that day: they are never
 * summed across days or platforms (that would count a person twice), so a reader takes one platform's value for one day.
 * The video counts are additive across days.
 */
return new class extends Migration
{
    private const COLUMNS = ['reach', 'frequency', 'video_views', 'video_p25', 'video_p50', 'video_p75', 'video_p100', 'video_avg_watch_seconds'];

    public function up(): void
    {
        Schema::table('metric_snapshots', function (Blueprint $table) {
            $table->unsignedBigInteger('reach')->nullable();
            $table->decimal('frequency', 8, 3)->nullable();
            $table->unsignedBigInteger('video_views')->nullable();
            $table->unsignedBigInteger('video_p25')->nullable();
            $table->unsignedBigInteger('video_p50')->nullable();
            $table->unsignedBigInteger('video_p75')->nullable();
            $table->unsignedBigInteger('video_p100')->nullable();
            $table->decimal('video_avg_watch_seconds', 8, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('metric_snapshots', function (Blueprint $table) {
            $table->dropColumn(self::COLUMNS);
        });
    }
};
