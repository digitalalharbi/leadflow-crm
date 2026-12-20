<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Old sheet imports stop counting as late first contact; real recent leads stay late. */
class BackfillHistoryImportedLeadsTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_leads_dated_long_before_they_entered_are_marked_as_history(): void
    {
        $t = $this->provisionTenant('Backfill Co');

        [$old, $recent] = $this->asTenant($t['tenant'], function () {
            $make = fn (string $phone) => Lead::create(['full_name' => 'Lead '.$phone, 'phone' => $phone, 'phone_normalized' => $phone, 'status' => 'new', 'provider' => 'manual']);

            return [$make('+966500000051'), $make('+966500000052')];
        });

        foreach ([$old, $recent] as $lead) {
            DB::table('lead_activities')->insert([
                'uuid' => (string) Str::uuid(), 'tenant_id' => $lead->tenant_id, 'lead_id' => $lead->id,
                'type' => 'created', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('leads')->where('id', $old->id)->update(['created_at' => now()->subDays(47), 'history_imported_at' => null]);
        DB::table('leads')->where('id', $recent->id)->update(['created_at' => now()->subDays(2), 'history_imported_at' => null]);

        (require database_path('migrations/2026_12_21_100000_backfill_history_imported_leads.php'))->up();

        $this->assertNotNull(DB::table('leads')->where('id', $old->id)->value('history_imported_at'));
        $this->assertNull(DB::table('leads')->where('id', $recent->id)->value('history_imported_at'));
    }
}
