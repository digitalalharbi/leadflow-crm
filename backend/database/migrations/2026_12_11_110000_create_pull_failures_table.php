<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A pulled row that could not be ingested, kept so somebody can see it.
 *
 * Only the provider's own id and the reason: never the row itself, which holds a name and a phone number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pull_failures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('integration_id')->constrained()->cascadeOnDelete();
            $table->string('row_key', 120);
            $table->string('error', 300);
            $table->unsignedInteger('attempts')->default(1);
            $table->timestamp('first_failed_at');
            $table->timestamp('last_failed_at');
            $table->timestamps();

            $table->unique(['integration_id', 'row_key']);
            $table->index(['tenant_id', 'last_failed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pull_failures');
    }
};
