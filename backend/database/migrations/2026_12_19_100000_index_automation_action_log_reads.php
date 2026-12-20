<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The automation centre counts the action log by result and period, and joins it to leads. Additive indexes only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_action_logs', function (Blueprint $table) {
            $table->index(['tenant_id', 'result', 'happened_at'], 'aal_tenant_result_time_index');
            $table->index(['tenant_id', 'lead_id', 'result'], 'aal_tenant_lead_result_index');
        });
    }

    public function down(): void
    {
        Schema::table('automation_action_logs', function (Blueprint $table) {
            $table->dropIndex('aal_tenant_result_time_index');
            $table->dropIndex('aal_tenant_lead_result_index');
        });
    }
};
