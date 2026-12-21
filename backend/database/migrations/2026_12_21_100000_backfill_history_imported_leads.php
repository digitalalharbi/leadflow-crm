<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Leads brought in from a sheet before the history flag existed were dated when they were really made, but never
 * marked as history, so every one of them read as "not contacted for weeks" and sat past the first-contact target.
 *
 * The trace that survives is the lead's own "created" activity: it is written when the row really entered the
 * system. A lead dated more than seven days before that moment (the rule the importers use today) was history.
 * Nothing is deleted or changed except the one flag, and only where it is still empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            update leads
            set history_imported_at = entered.at
            from (
                select lead_id, min(created_at) as at
                from lead_activities
                where type = 'created'
                group by lead_id
            ) as entered
            where entered.lead_id = leads.id
              and leads.history_imported_at is null
              and leads.created_at < entered.at - interval '7 days'
        SQL);
    }

    public function down(): void
    {
        // The flag cannot be told apart from one set by an importer afterwards; leaving it is the safe direction.
    }
};
