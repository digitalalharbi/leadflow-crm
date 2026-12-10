<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A pull that fails is retried later each time, not every five minutes forever.
 *
 * Additive only: both columns default to "no failures, try now", so every
 * existing row behaves exactly as it did before this migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('integrations', function (Blueprint $table) {
            $table->unsignedSmallInteger('consecutive_failures')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('integrations', function (Blueprint $table) {
            $table->dropColumn(['consecutive_failures', 'next_attempt_at']);
        });
    }
};
