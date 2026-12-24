<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The real-estate sales template, as data on the project rather than a second product.
 *
 * `sales_template` names the template a project uses (null = the general CRM, unchanged) and
 * `sales_template_config` carries what a manager may tune: which stages apply, how long a hold
 * lasts, the visit rules (rep and unit overlap, capacity per slot, buffer). A property says where
 * its availability comes from and when somebody last confirmed it, so a screen can tell a
 * verified "available" from one nobody has looked at. A lead gets one place to say how the
 * customer consented to being contacted, and a unit type to record what they asked for.
 *
 * Additive and nullable everywhere: nothing existing changes meaning.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->string('sales_template', 40)->nullable();
            $table->jsonb('sales_template_config')->nullable();
        });

        Schema::table('properties', function (Blueprint $table) {
            $table->string('unit_type', 60)->nullable();
            $table->string('availability_source', 24)->default('manual');   // manual · inventory_feed · developer_confirmed
            $table->timestamp('availability_verified_at')->nullable();
            $table->foreignId('availability_verified_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->string('preferred_unit_type', 60)->nullable();
            $table->text('consent_note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('leads', fn (Blueprint $t) => $t->dropColumn(['preferred_unit_type', 'consent_note']));
        Schema::table('properties', function (Blueprint $t) {
            $t->dropConstrainedForeignId('availability_verified_by');
            $t->dropColumn(['unit_type', 'availability_source', 'availability_verified_at']);
        });
        Schema::table('projects', fn (Blueprint $t) => $t->dropColumn(['sales_template', 'sales_template_config']));
    }
};
