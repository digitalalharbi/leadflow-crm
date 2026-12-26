<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A channel fix (retry a sync, reconnect, fix a channel) moves no lead figure, so it has no metric.
 * Additive and reversible: widens a NOT NULL column; the table's own create migration is left as it ran.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE recommended_actions ALTER COLUMN metric DROP NOT NULL');
    }

    public function down(): void
    {
        DB::statement("UPDATE recommended_actions SET metric = '' WHERE metric IS NULL");
        DB::statement('ALTER TABLE recommended_actions ALTER COLUMN metric SET NOT NULL');
    }
};
