<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The contact-attempt sequence: after a lead is accepted, somebody must try to reach it, again and again at the
 * gaps the workspace chose, up to a ceiling, and then a manager is told. No AI and no WhatsApp: the steps are a
 * person's calls, so the sequence runs on a workspace with no external channel at all.
 *
 * Three tables. The sequence is the rule (per project, or the workspace default when project_id is null); a run
 * is one lead going through it (at most one ACTIVE run per lead, enforced by the index, so two workers cannot
 * start it twice); a step is the log of everything that happened, keyed so the same moment cannot be written, or
 * announced, twice. Everything is additive and the sequence is OFF until someone turns it on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_sequences', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->boolean('is_enabled')->default(false);
            // Minutes after a lead is accepted (or assigned) until the first attempt is due.
            $table->unsignedInteger('first_due_minutes')->default(15);
            // Minutes to wait after the 1st, 2nd, ... unanswered attempt; the last gap repeats.
            $table->jsonb('gaps');
            $table->unsignedSmallInteger('max_attempts')->default(5);
            $table->boolean('working_hours_only')->default(true);
            // A step nobody acted on this long after it was due counts as missed.
            $table->unsignedInteger('missed_grace_minutes')->default(60);
            $table->unsignedSmallInteger('max_missed')->default(2);
            // Bumped on every edit; each run remembers the version it started under.
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'is_enabled']);
        });

        DB::statement('create unique index contact_sequences_project_unique on contact_sequences (tenant_id, project_id) where project_id is not null');
        DB::statement('create unique index contact_sequences_default_unique on contact_sequences (tenant_id) where project_id is null');

        Schema::create('contact_sequence_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_sequence_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('sequence_version');
            // active | completed (reached) | stopped | exhausted | failed
            $table->string('status', 12)->default('active');
            $table->string('stop_reason', 40)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('missed')->default(0);
            $table->timestamp('next_due_at')->nullable();
            $table->foreignId('follow_up_id')->nullable()->constrained('follow_ups')->nullOnDelete();
            // Fencing: every transition says which fence it saw; the first to move it wins and the other does nothing.
            $table->unsignedInteger('fence')->default(0);
            $table->unsignedSmallInteger('failures')->default(0);
            $table->timestamp('retry_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('started_at')->useCurrent();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'next_due_at']);
            $table->index(['tenant_id', 'lead_id']);
        });

        DB::statement("create unique index contact_sequence_runs_one_active on contact_sequence_runs (lead_id) where status = 'active'");

        Schema::create('contact_sequence_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_sequence_run_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('attempt')->default(0);
            // started | scheduled | attempt | missed | escalated | completed | stopped | exhausted | failed | retried
            $table->string('kind', 16);
            $table->string('result', 8)->default('ok');
            $table->string('detail', 255)->nullable();
            // run + kind + attempt: the same moment is written, and announced, once.
            $table->string('idempotency_key', 80);
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['contact_sequence_run_id', 'idempotency_key'], 'contact_sequence_steps_once');
            $table->index(['tenant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_sequence_steps');
        Schema::dropIfExists('contact_sequence_runs');
        Schema::dropIfExists('contact_sequences');
    }
};
