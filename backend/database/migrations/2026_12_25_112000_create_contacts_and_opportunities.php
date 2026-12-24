<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One person, several opportunities.
 *
 * `contacts` is the person (one per normalised phone inside a workspace; an email-only person has one per email).
 * A lead is that person's opportunity in one project. Until now `leads` carried a unique (tenant, phone), which made the
 * second project's enquiry silently re-engage the first project's lead and lose what it was about. The unique index now
 * says what is true: one opportunity per person per project.
 *
 * Additive in effect: every existing row satisfies the new index (it was stricter), `contact_id` is nullable and filled
 * for new leads and by `leadflow:contacts-link` for old ones, with a preview. Nothing is merged, split or re-classified.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contacts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('phone_normalized', 32)->nullable();
            $table->string('email_normalized', 255)->nullable();
            $table->string('display_name', 255)->nullable();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'phone_normalized'], 'contacts_tenant_phone_unique');
            $table->index(['tenant_id', 'email_normalized']);
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->foreignId('contact_id')->nullable()->after('tenant_id')->constrained('contacts')->nullOnDelete();
            $table->index(['tenant_id', 'contact_id']);
        });

        // Soft-deleted rows still hold their number, as before; a lead with no project is "project 0".
        DB::statement('create unique index leads_tenant_project_phone_unique on leads (tenant_id, coalesce(project_id, 0), phone_normalized)');
        DB::statement('alter table leads drop constraint leads_tenant_phone_unique');
    }

    public function down(): void
    {
        // Raw on purpose: the query builder's exists() wraps a GROUP BY query as `select *`, which PostgreSQL refuses (42803),
        // so this guard used to fail with a SQL error instead of its message, and on a clean table too.
        $clash = DB::selectOne('select 1 as clash from leads where phone_normalized is not null group by tenant_id, phone_normalized having count(*) > 1 limit 1') !== null;

        if ($clash) {
            throw new RuntimeException('Cannot restore the one-lead-per-phone index: a person already has opportunities in several projects.');
        }

        DB::statement('alter table leads add constraint leads_tenant_phone_unique unique (tenant_id, phone_normalized)');
        DB::statement('drop index leads_tenant_project_phone_unique');

        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'contact_id']);
            $table->dropConstrainedForeignId('contact_id');
        });

        Schema::dropIfExists('contacts');
    }
};
