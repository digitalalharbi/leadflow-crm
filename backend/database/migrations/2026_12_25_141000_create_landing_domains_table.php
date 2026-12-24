<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * A custom domain for a landing page — OWNERSHIP ONLY (lane E, Lead-to-Revenue §6).
 *
 * A workspace claims a hostname and proves it owns it by publishing a DNS TXT record at `_mohtam-verify.<hostname>`. That is all
 * this table is: the claim, the proof and the last check. Serving the page on that hostname and its certificate (TLS) are an
 * external infrastructure step that does not exist in the product yet, and nothing here says otherwise: a verified domain is
 * reported with `service = BLOCKED_EXTERNAL`.
 *
 * Several workspaces may START a claim on the same name — a claim alone proves nothing and must not lock the real owner out —
 * but only ONE may hold it verified: a partial unique index on verified rows.
 *
 * Additive: a new table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('landing_domains', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('landing_form_id')->nullable()->constrained('landing_forms')->nullOnDelete();
            $table->string('hostname', 253);
            $table->string('verification_token', 48);
            $table->string('status', 16)->default('pending');
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->string('last_result', 24)->nullable();
            $table->unsignedInteger('check_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'hostname'], 'landing_domains_tenant_host_unique');
            $table->index('hostname');
        });

        DB::statement("CREATE UNIQUE INDEX landing_domains_one_verified_holder ON landing_domains (hostname) WHERE status = 'verified'");
    }

    public function down(): void
    {
        Schema::dropIfExists('landing_domains');
    }
};
