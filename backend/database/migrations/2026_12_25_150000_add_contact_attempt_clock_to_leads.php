<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Contact attempts as a measurable clock (lane F, Lead-to-Revenue §7).
 *
 * `first_contact_at` answers "when did the lead's status first say contact happened"; it moves with a stage change
 * and says nothing about who acted. Two more facts are what a manager needs to know whether a team is working its
 * leads:
 *
 *   first_attempt_at   the first time a PERSON tried to reach the lead (call, WhatsApp, email), reached or not
 *   first_reached_at   the first time a person actually reached them (a conversation, or the customer answered)
 *
 * An automatic message never sets either. `lead_activities.attempt_outcome` carries what each attempt came to
 * (reached / no_answer / wrong_number / ...). Additive and backward compatible; the backfill reads only what is
 * already recorded and never invents a time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->timestamp('first_attempt_at')->nullable()->after('first_contact_at');
            $table->timestamp('first_reached_at')->nullable()->after('first_attempt_at');
            $table->index(['tenant_id', 'first_attempt_at'], 'leads_tenant_first_attempt_idx');
        });

        Schema::table('lead_activities', function (Blueprint $table) {
            $table->string('attempt_outcome', 24)->nullable()->after('type');
        });

        // Only people count: an activity with no user is a rule or the system.
        $attempts = "'called','no_answer','contacted','whatsapp_clicked','whatsapp_sent','email_sent'";

        DB::statement("
            update leads set first_attempt_at = a.first_at
            from (
                select lead_id, min(created_at) as first_at from lead_activities
                where user_id is not null and type in ({$attempts}) group by lead_id
            ) a
            where a.lead_id = leads.id and leads.first_attempt_at is null
        ");

        DB::statement("
            update leads set first_reached_at = a.first_at
            from (
                select lead_id, min(created_at) as first_at from lead_activities
                where user_id is not null and type = 'contacted' group by lead_id
            ) a
            where a.lead_id = leads.id and leads.first_reached_at is null
        ");
    }

    public function down(): void
    {
        Schema::table('lead_activities', fn (Blueprint $table) => $table->dropColumn('attempt_outcome'));
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex('leads_tenant_first_attempt_idx');
            $table->dropColumn(['first_attempt_at', 'first_reached_at']);
        });
    }
};
