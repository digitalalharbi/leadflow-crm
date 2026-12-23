<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What an open deal is expected to close for, and how likely each stage is to close.
 *
 * `expected_value_minor` is entered by a person, never derived: a deal with no value is
 * "—" in the forecast, not zero and not the project's starting price. It is separate from
 * `deal_value_minor`, which is what a won deal actually closed for.
 *
 * `stage_probabilities` is a workspace's own chance of closing per stage, in percent,
 * e.g. {"qualified": 40}. Null (or a missing stage) means "derive it from this workspace's
 * own history, or show a dash when there is not enough of it".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->unsignedBigInteger('expected_value_minor')->nullable()->after('deal_value_minor');
        });

        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->jsonb('stage_probabilities')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', fn (Blueprint $t) => $t->dropColumn('stage_probabilities'));
        Schema::table('leads', fn (Blueprint $t) => $t->dropColumn('expected_value_minor'));
    }
};
