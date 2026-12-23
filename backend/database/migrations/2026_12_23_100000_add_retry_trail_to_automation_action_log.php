<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A failed step is classified, and a transient one is tried again by itself.
 *
 * The history row keeps one line: how many tries so far, when the next is due, why the
 * last one failed (a group a person can act on) and the trail of every earlier try, so
 * "who did what, and what happened" survives a retry instead of being overwritten by it.
 * Additive only: every existing row reads as one try with no trail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_action_logs', function (Blueprint $table) {
            $table->string('failure_group', 32)->nullable()->after('result');
            $table->unsignedSmallInteger('attempts')->default(1)->after('failure_group');
            $table->timestamp('next_retry_at')->nullable()->after('attempts');
            $table->jsonb('attempt_trail')->nullable()->after('next_retry_at');
        });
    }

    public function down(): void
    {
        Schema::table('automation_action_logs', function (Blueprint $table) {
            $table->dropColumn(['failure_group', 'attempts', 'next_retry_at', 'attempt_trail']);
        });
    }
};
