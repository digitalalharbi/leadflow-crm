<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reusable report layouts: the order, switches, audiences and chosen figures of a report, saved once and
 * started from again. A layout holds no data and no link — only which components, in what order — so it
 * is tenant-wide, and what a person may put in a report is still decided when a report is saved from it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_layouts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 120);
            $table->jsonb('layout');
            $table->boolean('compare')->default(false);
            $table->unsignedSmallInteger('days')->default(30);
            $table->timestamps();

            $table->index(['tenant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_layouts');
    }
};
