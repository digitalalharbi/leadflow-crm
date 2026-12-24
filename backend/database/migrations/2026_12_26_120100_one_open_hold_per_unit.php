<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * One unit, one open hold: the database refuses a second pending or confirmed reservation on the same unit, so two
 * reps pressing "reserve" at the same moment can never both win, whatever the application does or forgets to do.
 *
 * Partial and additive: it only constrains open holds, and a unit may have any number of ended ones. If a workspace
 * already holds a unit twice (data from before this rule) the index is NOT created and the duplicates are logged, so a
 * deploy never fails or silently cancels somebody's reservation; the application's own lock still guards those units
 * and the log names what a person has to settle.
 */
return new class extends Migration
{
    private const INDEX = 'reservations_one_open_hold_per_unit';

    public function up(): void
    {
        $duplicates = DB::table('reservations')
            ->whereNotNull('property_id')->whereIn('status', ['pending', 'confirmed'])
            ->groupBy('property_id')->havingRaw('count(*) > 1')->pluck('property_id');

        if ($duplicates->isNotEmpty()) {
            Log::warning('reservations_one_open_hold_per_unit_skipped', ['units_held_twice' => $duplicates->count(), 'property_ids' => $duplicates->take(50)->all()]);

            return;
        }

        DB::statement('create unique index if not exists '.self::INDEX." on reservations (property_id) where property_id is not null and status in ('pending', 'confirmed')");
    }

    public function down(): void
    {
        DB::statement('drop index if exists '.self::INDEX);
    }
};
