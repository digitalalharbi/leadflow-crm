<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A history row keeps what was to be done, so a person can approve it, or try it again, from the same row. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_action_logs', function (Blueprint $table) {
            $table->jsonb('action')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('decided_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('automation_action_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('decided_by');
            $table->dropColumn(['action', 'decided_at']);
        });
    }
};
