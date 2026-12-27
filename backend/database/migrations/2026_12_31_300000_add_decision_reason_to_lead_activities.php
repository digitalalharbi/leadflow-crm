<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Why a stage changed, in a person's own words: one nullable column on the activity that already records the change.
 * Additive and non-destructive: no existing row is touched, and a row without a reason reads as absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_activities', function (Blueprint $table) {
            $table->string('decision_reason', 500)->nullable()->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('lead_activities', function (Blueprint $table) {
            $table->dropColumn('decision_reason');
        });
    }
};
