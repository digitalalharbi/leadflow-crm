<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Qualification per project, and a verdict that remembers which rules gave it.
 *
 * A project may carry its own profile; a project without one follows the workspace's. Each profile has a version
 * that moves whenever its behaviour changes, and a lead's verdict stores that version and a confidence (how much
 * of what the rules ask was actually known), so "why is this lead qualified" is answerable months later.
 * Additive: the existing workspace profile keeps working unchanged (project_id stays null).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('qualification_profiles', function (Blueprint $table) {
            $table->foreignId('project_id')->nullable()->after('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version')->default(1)->after('min_matches');
        });

        Schema::table('qualification_profiles', function (Blueprint $table) {
            $table->dropUnique(['tenant_id']);
        });

        DB::statement('create unique index qualification_profiles_workspace_unique on qualification_profiles (tenant_id) where project_id is null');
        DB::statement('create unique index qualification_profiles_project_unique on qualification_profiles (tenant_id, project_id) where project_id is not null');

        Schema::table('leads', function (Blueprint $table) {
            // The profile version that produced the verdict, and the share (0-100) of enabled criteria that were known.
            $table->unsignedInteger('qualification_rule_version')->nullable()->after('qualification_explain');
            $table->unsignedSmallInteger('qualification_confidence')->nullable()->after('qualification_rule_version');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn(['qualification_rule_version', 'qualification_confidence']);
        });

        DB::statement('drop index if exists qualification_profiles_workspace_unique');
        DB::statement('drop index if exists qualification_profiles_project_unique');

        Schema::table('qualification_profiles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('project_id');
            $table->dropColumn('version');
            $table->unique('tenant_id');
        });
    }
};
