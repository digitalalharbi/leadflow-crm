<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sales teams: a named group of people in one workspace, so a monthly goal can belong to a group.
 * Additive: two new tables and one nullable column on `sales_goals`. No existing row changes. The goals' unique index is
 * rebuilt to also key on the team, so a team's goal never collides with the workspace's.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_teams', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('tenant_id');
        });

        Schema::create('sales_team_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sales_team_id')->constrained('sales_teams')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['sales_team_id', 'user_id']);
        });

        Schema::table('sales_goals', function (Blueprint $table) {
            $table->foreignId('sales_team_id')->nullable()->after('user_id')->constrained('sales_teams')->cascadeOnDelete();
        });

        DB::statement('drop index if exists sales_goals_unique');
        DB::statement('create unique index sales_goals_unique on sales_goals (tenant_id, coalesce(user_id, 0), coalesce(sales_team_id, 0), period, metric)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists sales_goals_unique');
        Schema::table('sales_goals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sales_team_id');
        });
        DB::statement('create unique index sales_goals_unique on sales_goals (tenant_id, coalesce(user_id, 0), period, metric)');
        Schema::dropIfExists('sales_team_members');
        Schema::dropIfExists('sales_teams');
    }
};
