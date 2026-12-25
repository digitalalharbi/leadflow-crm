<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive and nullable: which company a failed job belonged to (see TenantTaggedFailedJobs). Existing rows stay NULL
 * ("unattributed"); nothing is backfilled because a payload is never read to guess. No foreign key, on purpose: the
 * table is a log and a deleted company must not be able to block or cascade it. Risk: a small index on a log table;
 * `down()` drops both.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('failed_jobs', 'tenant_id')) {
            Schema::table('failed_jobs', function (Blueprint $table) {
                $table->unsignedBigInteger('tenant_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('failed_jobs', 'tenant_id')) {
            Schema::table('failed_jobs', fn (Blueprint $table) => $table->dropColumn('tenant_id'));
        }
    }
};
