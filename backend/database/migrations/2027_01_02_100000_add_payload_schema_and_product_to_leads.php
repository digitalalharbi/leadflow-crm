<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two additive columns on leads, nothing rewritten.
 *
 * payload_schema: the version of the shape of the stored raw record (`provider_payload`). 1 is the shape before versioning existed, so
 * every earlier row reads 1 through the column default (a metadata-only change, no data is touched); `IncomingLead::PAYLOAD_SCHEMA` is
 * what new rows are stamped with, and is raised only when the stored shape changes.
 *
 * product_id: the product the customer asked about, as the form or the source named it (free text, up to 120 characters; the product is
 * not a table of its own yet). Null when nobody said: it is never guessed from the project or the campaign and never back-filled. Indexed
 * with tenant_id first, like every customer table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->unsignedSmallInteger('payload_schema')->nullable()->default(1);
            $table->string('product_id', 120)->nullable();
            $table->index(['tenant_id', 'product_id'], 'leads_tenant_product_index');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex('leads_tenant_product_index');
            $table->dropColumn(['payload_schema', 'product_id']);
        });
    }
};
