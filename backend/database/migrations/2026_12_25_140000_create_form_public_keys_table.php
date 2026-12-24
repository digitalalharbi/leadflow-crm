<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Public keys for a form that lives on a website the customer owns (lane E, Lead-to-Revenue §6, "external form").
 *
 * One key is scoped to ONE form of ONE workspace (and so to that form's project). It carries the origins the browser
 * path may be called from, and a signing secret for the server-to-server webhook. The key itself is held only as a
 * SHA-256 hash (it is looked up by hash and never shown again, only its first characters); the signing secret is held
 * encrypted because a signature can only be checked with it, and is shown once, when it is made.
 *
 * Additive: a new table. Nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('form_public_keys', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('landing_form_id')->constrained('landing_forms')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('key_prefix', 16);
            $table->char('key_hash', 64)->unique();
            $table->text('signing_secret');
            $table->jsonb('allowed_origins')->nullable();
            $table->string('status', 16)->default('active');
            $table->timestamp('last_used_at')->nullable();
            $table->unsignedBigInteger('accepted_count')->default(0);
            $table->unsignedBigInteger('refused_count')->default(0);
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'landing_form_id'], 'form_public_keys_tenant_form_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('form_public_keys');
    }
};
