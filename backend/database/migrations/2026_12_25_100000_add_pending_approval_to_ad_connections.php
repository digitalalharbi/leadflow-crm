<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A hand-typed ad connection that is being moved to an approval keeps working until the move is proven.
 *
 * The approval's tokens wait here (encrypted by the model) while a read with them is compared with what the workspace
 * already holds; only then do they replace the old keys. Additive: nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ad_connections', function (Blueprint $table) {
            $table->text('pending_credentials')->nullable();
            $table->string('migration_state', 24)->nullable();
            $table->string('migration_note', 64)->nullable();
            $table->timestamp('migration_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ad_connections', function (Blueprint $table) {
            $table->dropColumn(['pending_credentials', 'migration_state', 'migration_note', 'migration_at']);
        });
    }
};
