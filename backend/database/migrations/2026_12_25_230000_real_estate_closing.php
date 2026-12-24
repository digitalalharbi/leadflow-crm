<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Closing a real-estate deal as steps on the opportunity, and the money a person confirmed.
 *
 *  - `deal_steps`   offer → booking → closing for one customer. A rejected or withdrawn offer, a cancelled
 *                   booking and a lost deal each carry a reason; nothing is closed silently.
 *  - `deal_entries` a cost or a revenue figure a person confirmed (amount, day, who, note). The owner report
 *                   reads these; it never derives a cost or a revenue from a guess. A revenue entry belongs to
 *                   a customer whose sale is confirmed, a cost to a project (or the whole workspace).
 *  - `reservations.extended_count`  how many times a hold was extended.
 *
 * Additive everywhere.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deal_steps', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('property_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('reservation_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 16);                  // offer · booking · closing
            $table->string('status', 16)->default('open'); // open · accepted · rejected · withdrawn · done · cancelled
            $table->bigInteger('amount_minor')->nullable();
            $table->timestamp('valid_until')->nullable();
            $table->string('reason', 255)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'lead_id', 'kind']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('deal_entries', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('kind', 12);                  // cost · revenue
            $table->bigInteger('amount_minor');
            $table->date('occurred_on');
            $table->string('label', 120)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at');
            $table->timestamps();

            $table->index(['tenant_id', 'kind', 'occurred_on']);
            $table->index(['tenant_id', 'project_id']);
        });

        Schema::table('reservations', function (Blueprint $table) {
            $table->unsignedSmallInteger('extended_count')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('reservations', fn (Blueprint $t) => $t->dropColumn('extended_count'));
        Schema::dropIfExists('deal_entries');
        Schema::dropIfExists('deal_steps');
    }
};
