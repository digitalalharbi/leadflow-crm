<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The outcome-feedback ledger: what each sales outcome was, whether it may go back to the ad platform,
 * and what the platform answered.
 *
 * Additive only. `conversion_exports` keeps every column; it gains a stable event id (the dedupe key the
 * platform sees), the consent state at the time, the basis of the value, and a reason when it is held back.
 * `conversion_export_attempts` is the response log — one row per try, never holding an identifier.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversion_exports', function (Blueprint $table) {
            $table->string('event_id', 40)->nullable()->after('event');
            $table->foreignId('project_id')->nullable()->after('lead_id')->constrained()->nullOnDelete();
            $table->string('consent_state', 16)->nullable();
            $table->string('value_basis', 16)->nullable();
            $table->string('blocked_reason', 40)->nullable();
            $table->timestamp('last_attempt_at')->nullable();
        });

        // The same outcome of the same lead on the same platform is always the same id, so a platform that is told
        // twice counts once. Existing rows get theirs from the same formula the application uses.
        DB::statement("UPDATE conversion_exports SET event_id = 'mhtm_' || md5(tenant_id || ':' || lead_id || ':' || platform || ':' || event) WHERE event_id IS NULL");
        DB::statement('UPDATE conversion_exports SET project_id = (SELECT leads.project_id FROM leads WHERE leads.id = conversion_exports.lead_id) WHERE project_id IS NULL');

        Schema::table('conversion_exports', function (Blueprint $table) {
            $table->unique(['tenant_id', 'event_id'], 'conversion_exports_event_id_unique');
            $table->index(['tenant_id', 'platform', 'status', 'created_at'], 'conversion_exports_ledger_idx');
            $table->index(['tenant_id', 'project_id', 'created_at'], 'conversion_exports_project_idx');
        });

        Schema::create('conversion_export_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversion_export_id')->constrained('conversion_exports')->cascadeOnDelete();
            $table->string('event_id', 40);
            $table->string('platform', 32);
            // accepted | rejected | error | blocked
            $table->string('outcome', 16);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('reason', 40)->nullable();
            $table->string('response_excerpt', 300)->nullable();
            $table->json('summary')->nullable();
            $table->timestamp('attempted_at');
            $table->timestamp('created_at')->nullable();

            $table->index(['tenant_id', 'conversion_export_id', 'attempted_at'], 'conversion_attempts_export_idx');
            $table->index(['tenant_id', 'platform', 'attempted_at'], 'conversion_attempts_platform_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversion_export_attempts');

        Schema::table('conversion_exports', function (Blueprint $table) {
            $table->dropIndex('conversion_exports_ledger_idx');
            $table->dropIndex('conversion_exports_project_idx');
            $table->dropUnique('conversion_exports_event_id_unique');
            $table->dropConstrainedForeignId('project_id');
            $table->dropColumn(['event_id', 'consent_state', 'value_basis', 'blocked_reason', 'last_attempt_at']);
        });
    }
};
