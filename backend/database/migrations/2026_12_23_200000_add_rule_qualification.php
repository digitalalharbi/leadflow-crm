<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Qualification that does not need the AI agent.
 *
 * One profile per workspace holds its criteria; each lead remembers who decided its status (a rule, a person,
 * the answers) and why, so the screen can show which criteria matched and a person's decision is never
 * overwritten by a rule. Additive: nothing existing is touched, and the profile is off until the workspace
 * turns it on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('qualification_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_enabled')->default(false);
            $table->jsonb('criteria');
            // How many optional criteria must match, besides every required one, for "qualified".
            $table->unsignedSmallInteger('min_matches')->default(2);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique('tenant_id');
        });

        Schema::table('leads', function (Blueprint $table) {
            // rule | manual | answers: who decided qualification_status. Null: nobody has (a new lead).
            $table->string('qualification_source', 12)->nullable()->after('qualified_at');
            $table->string('qualification_reason', 40)->nullable()->after('qualification_source');
            $table->string('qualification_note', 255)->nullable()->after('qualification_reason');
            // The criteria and what each one found, when a rule decided.
            $table->jsonb('qualification_explain')->nullable()->after('qualification_note');
            $table->timestamp('qualification_decided_at')->nullable()->after('qualification_explain');
            $table->foreignId('qualification_decided_by')->nullable()->after('qualification_decided_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('qualification_decided_by');
            $table->dropColumn(['qualification_source', 'qualification_reason', 'qualification_note', 'qualification_explain', 'qualification_decided_at']);
        });

        Schema::dropIfExists('qualification_profiles');
    }
};
