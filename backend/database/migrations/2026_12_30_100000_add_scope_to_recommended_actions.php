<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An action can be about one source, one campaign or one ad, so its effect is measured over exactly those leads.
 * Additive: two nullable columns; existing rows keep measuring the whole workspace (or their project).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recommended_actions', function (Blueprint $table) {
            $table->string('scope_kind', 12)->nullable();
            $table->string('scope_ref', 190)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('recommended_actions', function (Blueprint $table) {
            $table->dropColumn(['scope_kind', 'scope_ref']);
        });
    }
};
