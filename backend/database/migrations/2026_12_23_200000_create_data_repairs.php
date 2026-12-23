<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The record of every historical-data repair a person applied: what changed, from what to what, by whom, and the
 * thirty-day window in which one press puts it back. Additive: it adds a table and touches no existing one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_repairs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            // attribution | duplicates | stuck_state | stuck_messages | counts
            $table->string('kind', 24);
            // The record the repair is about (a lead's uuid, or a message's), so an applied repair is found again.
            $table->string('subject_key', 64);
            $table->string('subject_label', 190)->nullable();
            // applied | undone
            $table->string('status', 12)->default('applied');
            // [{table, id, field, before, after}] — the previous values, which are what undo writes back.
            $table->jsonb('edits');
            // Rows that changed owner (a merge): {table: [ids]}.
            $table->jsonb('moved')->nullable();
            $table->jsonb('notes')->nullable();
            $table->foreignId('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('applied_at');
            $table->timestamp('expires_at');
            $table->foreignId('undone_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'applied_at']);
            $table->index(['tenant_id', 'kind', 'subject_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_repairs');
    }
};
