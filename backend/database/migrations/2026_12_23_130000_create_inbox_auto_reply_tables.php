<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per workspace: which saved message answers on which channel. When the team is open is the workspace's own working hours.
        Schema::create('inbox_auto_reply_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->boolean('respect_quiet_hours')->default(true);
            // {first_reply: {whatsapp: {enabled, template_id}, email: {…}}, out_of_hours: {…}}
            $table->jsonb('rules')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique('tenant_id');
        });

        // What the engine decided for each customer message: sent, waiting for its hour, or why not.
        Schema::create('inbox_auto_replies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('channel', 20);
            $table->unsignedBigInteger('trigger_message_id');
            $table->unsignedBigInteger('lead_message_id')->nullable();
            $table->string('status', 20)->default('pending');
            $table->string('reason', 200)->nullable();
            $table->timestampTz('run_at');
            $table->timestampTz('resolved_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'trigger_message_id', 'kind']);
            $table->index(['tenant_id', 'lead_id', 'kind', 'created_at']);
            $table->index(['status', 'run_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_auto_replies');
        Schema::dropIfExists('inbox_auto_reply_settings');
    }
};
