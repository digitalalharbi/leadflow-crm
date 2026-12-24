<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A retrospective catch-up read of one lead source: "bring what this source has since that date". One row per request,
 * with the point it reached (so a stopped one resumes instead of starting over), what each pass found, and the source's
 * lead numbers before and after. Additive: adds a table, touches none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_catchups', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('integration_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            // The date the person chose: everything the source filed from then on is wanted.
            $table->timestamp('since_at');
            // queued | running | done | failed
            $table->string('status', 12)->default('queued');
            // The latest filing time already taken in; a resume reads from here (minus a day of slack), never from the start.
            $table->timestamp('checkpoint_at')->nullable();
            $table->unsignedInteger('fetched')->default(0);
            $table->unsignedInteger('processed')->default(0);
            $table->unsignedInteger('created')->default(0);
            $table->unsignedInteger('duplicates')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->unsignedSmallInteger('attempts')->default(0);
            // {events, leads} of this source before the first pass and after the last.
            $table->jsonb('before_counts')->nullable();
            $table->jsonb('after_counts')->nullable();
            $table->string('last_error', 300)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'integration_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_catchups');
    }
};
