<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Additive: the first count of each "needs a person" row seen in a workspace day, so the day can say whether it moved. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attention_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->string('key', 40);
            $table->unsignedInteger('count');
            $table->timestamp('seen_at');
            $table->unique(['tenant_id', 'day', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attention_snapshots');
    }
};
