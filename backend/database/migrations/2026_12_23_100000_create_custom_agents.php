<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agents a workspace writes for itself, and what each one did every time it ran.
 *
 * An agent here is a name, a role in the owner's words, a short list of tools picked from a fixed server-side
 * whitelist, a trigger and a mode. The whitelist, the daily cap and the "nothing changes without a person"
 * rule are enforced where the agent runs, never in the screen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('custom_agents', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->text('role');
            $table->jsonb('tools');
            // manual | schedule | condition
            $table->string('trigger', 12)->default('manual');
            $table->jsonb('trigger_config')->nullable();
            // recommend | auto
            $table->string('mode', 12)->default('recommend');
            $table->boolean('is_paused')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_run_at')->nullable();
            // ok | quiet | duplicate | skipped | failed
            $table->string('last_outcome', 12)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'name']);
            $table->index(['tenant_id', 'is_paused']);
        });

        Schema::create('custom_agent_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('custom_agent_id')->constrained()->cascadeOnDelete();
            // manual | schedule | condition
            $table->string('trigger', 12);
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            // ok | quiet | duplicate | skipped | failed
            $table->string('outcome', 12);
            // why it did not run: paused | daily_cap | condition_not_met
            $table->string('reason', 24)->nullable();
            $table->string('mode', 12);
            // ai | rules
            $table->string('engine', 8)->nullable();
            $table->unsignedSmallInteger('findings')->default(0);
            $table->unsignedSmallInteger('proposals')->default(0);
            $table->jsonb('tools_used')->nullable();
            $table->string('digest', 32)->nullable();
            $table->text('note')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'custom_agent_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('custom_agent_runs');
        Schema::dropIfExists('custom_agents');
    }
};
