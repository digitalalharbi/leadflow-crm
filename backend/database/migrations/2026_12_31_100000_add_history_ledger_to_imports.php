<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A history import keeps its dry-run report, who approved it and when it was rolled back. Additive: every existing import stays a standard one. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imports', function (Blueprint $table) {
            $table->string('kind', 20)->default('standard');
            $table->jsonb('dry_run_report')->nullable();
            $table->timestamp('dry_run_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rolled_back_at')->nullable();
            $table->unsignedInteger('rolled_back_leads')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('imports', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['kind', 'dry_run_report', 'dry_run_at', 'approved_at', 'rolled_back_at', 'rolled_back_leads']);
        });
    }
};
