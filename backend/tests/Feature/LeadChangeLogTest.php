<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Customer 360's change log: an edit records which fields really changed, from what, to what — and only to people who may open the lead. */
class LeadChangeLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_edit_records_only_the_fields_that_changed_with_old_and_new_values(): void
    {
        $t = $this->provisionTenant('Change Co');
        $lead = $this->asTenant($t['tenant'], fn () => Lead::create(['full_name' => 'سعود', 'city' => 'الرياض', 'phone_normalized' => '+966500000771', 'status' => 'new']));

        $this->actingAs($t['admin'])->patchJson("/api/v1/leads/{$lead->uuid}", ['full_name' => 'سعود', 'city' => 'جدة'])->assertOk();

        $entries = $this->actingAs($t['admin'])->getJson("/api/v1/leads/{$lead->uuid}/journey")->assertOk()->json('data.entries');
        $changes = collect($entries)->firstWhere('type', 'updated')['meta']['changes'];

        $this->assertSame(['city'], array_keys($changes));
        // jsonb does not keep key order, so each side is read by name.
        $this->assertSame('الرياض', $changes['city']['from']);
        $this->assertSame('جدة', $changes['city']['to']);
    }

    public function test_another_workspace_cannot_read_the_log_of_a_lead_it_does_not_own(): void
    {
        $a = $this->provisionTenant('Alpha Co');
        $b = $this->provisionTenant('Beta Co');
        $lead = $this->asTenant($a['tenant'], fn () => Lead::create(['full_name' => 'سعود', 'city' => 'الرياض', 'phone_normalized' => '+966500000772', 'status' => 'new']));
        $this->actingAs($a['admin'])->patchJson("/api/v1/leads/{$lead->uuid}", ['city' => 'جدة'])->assertOk();

        $this->actingAs($b['admin'])->getJson("/api/v1/leads/{$lead->uuid}/journey")->assertNotFound();
    }
}
