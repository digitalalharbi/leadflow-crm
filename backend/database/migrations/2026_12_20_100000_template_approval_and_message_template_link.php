<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two additive columns' worth of honesty.
 *
 * message_templates: where the Meta approval of a WhatsApp template stands (and why it was refused), and which
 * library entry a message was installed from, so installing the library twice never writes it twice.
 *
 * lead_messages: the template a message was written from, so "how did this template do" is a join and not a guess
 * from a name that a workspace may have renamed since.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('message_templates', function (Blueprint $table) {
            // Null on a template registered before approval was tracked: unknown, never assumed approved or refused.
            $table->string('approval_status', 16)->nullable()->after('meta_parameters');
            $table->string('approval_reason', 300)->nullable()->after('approval_status');
            $table->timestamp('approval_changed_at')->nullable()->after('approval_reason');
            $table->string('library_key', 64)->nullable()->after('approval_changed_at');
        });

        DB::statement('CREATE UNIQUE INDEX message_templates_library_unique ON message_templates (tenant_id, library_key) WHERE library_key IS NOT NULL');

        Schema::table('lead_messages', function (Blueprint $table) {
            $table->unsignedBigInteger('message_template_id')->nullable()->after('template_name');
            $table->index(['tenant_id', 'message_template_id'], 'lead_messages_template_idx');
        });

        // Messages sent before the link existed are matched by name inside the same workspace, once.
        DB::statement('UPDATE lead_messages m SET message_template_id = t.id FROM message_templates t WHERE m.template_name IS NOT NULL AND m.message_template_id IS NULL AND t.tenant_id = m.tenant_id AND t.name = m.template_name AND t.channel = m.channel');
    }

    public function down(): void
    {
        Schema::table('lead_messages', function (Blueprint $table) {
            $table->dropIndex('lead_messages_template_idx');
            $table->dropColumn('message_template_id');
        });

        DB::statement('DROP INDEX IF EXISTS message_templates_library_unique');

        Schema::table('message_templates', function (Blueprint $table) {
            $table->dropColumn(['approval_status', 'approval_reason', 'approval_changed_at', 'library_key']);
        });
    }
};
