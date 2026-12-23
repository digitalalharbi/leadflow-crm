<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The team's state of one conversation: closed, or put aside until a time. One row per person (lead).
        Schema::create('inbox_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('snoozed_until')->nullable();
            $table->timestamp('snoozed_at')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'lead_id']);
        });

        // What one person has read: everything up to a message, or the whole thread marked unread again.
        Schema::create('inbox_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('read_up_to_id')->default(0);
            $table->boolean('marked_unread')->default(false);
            $table->timestamps();

            $table->unique(['tenant_id', 'lead_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_reads');
        Schema::dropIfExists('inbox_conversations');
    }
};
