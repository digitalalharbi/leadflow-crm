<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a customer is: country (ISO 3166 alpha-2), region, who said so and how fine the answer is (`city` already exists). Additive and
 * nullable, so nothing existing changes and a lead with no answer stays null. Filled by `leads:backfill-geography` in batches, from the
 * phone's prefix only where no country was recorded.
 *
 * geo_source: stated_form | stated_source | stated_customer | phone_prefix_inferred.   geo_precision: country | region | city.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('country', 2)->nullable();
            $table->string('region', 80)->nullable();
            $table->string('geo_source', 24)->nullable();
            $table->string('geo_precision', 8)->nullable();
            // Set only by the batched backfill, so it can be undone without touching what anybody stated.
            $table->timestampTz('geo_backfilled_at')->nullable();
            $table->index(['tenant_id', 'country'], 'leads_tenant_country_index');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex('leads_tenant_country_index');
            $table->dropColumn(['country', 'region', 'geo_source', 'geo_precision', 'geo_backfilled_at']);
        });
    }
};
