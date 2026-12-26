<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The workspace's own names for the fixed sales stages ({"qualified": "مؤهل مبدئيًا"}); null keeps the product's words.
        Schema::table('tenant_settings', fn (Blueprint $t) => $t->jsonb('stage_labels')->nullable());
    }

    public function down(): void
    {
        Schema::table('tenant_settings', fn (Blueprint $t) => $t->dropColumn('stage_labels'));
    }
};
