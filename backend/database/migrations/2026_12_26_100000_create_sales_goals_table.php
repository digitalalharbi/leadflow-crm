<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A sales target for one month: a person's own, or the whole team's (user_id null). The target is a number somebody set;
 * what was achieved is never stored here, it is counted from the leads when the goal is read. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_goals', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->date('period');
            $table->string('metric', 16);
            $table->unsignedBigInteger('target');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'period']);
        });

        // One goal per person (or team), month and metric; NULL never collides in a unique index, so the team's is keyed on 0.
        DB::statement('create unique index sales_goals_unique on sales_goals (tenant_id, coalesce(user_id, 0), period, metric)');
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_goals');
    }
};
