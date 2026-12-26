<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Additive: a recommended action, from the signal that raised it to the measured change after it was carried out. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recommended_actions', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            // anomaly | insight | recommendation | agent
            $table->string('signal_kind', 24);
            $table->string('signal_ref', 64)->nullable();
            $table->text('reason');
            $table->string('action', 32);
            $table->boolean('sensitive')->default(false);
            $table->string('owner_role', 24)->nullable();
            $table->foreignId('owner_user_id')->nullable()->constrained('users')->nullOnDelete();
            // proposed | approved | executed | dismissed
            $table->string('status', 12)->default('proposed');
            // The one LeadCounters rule this action should move, and its value when it was approved and when measured.
            $table->string('metric', 40);
            $table->unsignedInteger('baseline')->nullable();
            $table->timestamp('baseline_at')->nullable();
            $table->unsignedInteger('after')->nullable();
            $table->timestamp('measured_at')->nullable();
            $table->foreignId('proposed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('executed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('executed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recommended_actions');
    }
};
