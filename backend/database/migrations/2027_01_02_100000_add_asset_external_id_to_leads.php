<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The provider's id of the media asset (video or image) a lead came from, when its own source payload named one.
 *
 * Additive and nullable: no existing row changes, nothing is back-filled (an old lead that never carried the id stays
 * null, shown as a dash, never zero and never a guess). The column holds an id only, no customer data.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('leads', 'asset_external_id')) {
            return;
        }

        Schema::table('leads', function (Blueprint $table) {
            $table->string('asset_external_id', 191)->nullable();
            $table->index(['tenant_id', 'asset_external_id'], 'leads_tenant_asset_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('leads', 'asset_external_id')) {
            return;
        }

        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex('leads_tenant_asset_idx');
            $table->dropColumn('asset_external_id');
        });
    }
};
