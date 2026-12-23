<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One bulk action over every lead matching a filter — frozen at the click, run in the background, with its progress.
 *
 * The ids are resolved when the person presses the button (tenant scope + what they may see), so the set cannot drift
 * while it runs: moving "new" leads to "contacted" would otherwise shrink its own filter halfway through. No lead
 * name, phone or other personal field is stored here — only ids and counts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_bulk_operations', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('action', 16);
            // What to apply: status, lost reason, temperature, tags, assignee — never personal data.
            $table->jsonb('params')->nullable();
            // The lead uuids this run covers, frozen when it was asked for.
            $table->jsonb('lead_ids');
            // The company the person was looking at, so a background run keeps the same limits.
            $table->string('company', 64)->nullable();
            // queued | running | done | failed
            $table->string('status', 10)->default('queued');
            $table->unsignedInteger('total');
            $table->unsignedInteger('processed')->default(0);
            $table->unsignedInteger('done')->default(0);
            // reason => count (not_found, forbidden, invalid, unchanged, failed)
            $table->jsonb('skipped')->nullable();
            $table->string('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_bulk_operations');
    }
};
