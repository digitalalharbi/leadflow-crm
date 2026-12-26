<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadSourceEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** One person who registered under two spellings and two ways of writing the number: the lead keeps one name, the history keeps each as written. */
class LeadRegistrationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_registration_keeps_the_name_and_phone_as_written_and_no_other_workspace_can_open_it(): void
    {
        $a = $this->provisionTenant('Regs A');
        $b = $this->provisionTenant('Regs B');

        $lead = $this->asTenant($a['tenant'], function () {
            $lead = Lead::create(['full_name' => 'سعود الغامدي', 'phone_normalized' => '+966501112299', 'status' => 'new']);
            LeadSourceEvent::create(['lead_id' => $lead->id, 'provider' => 'meta', 'form_name' => 'A', 'provider_lead_id' => 'r1', 'was_duplicate' => false, 'payload' => ['full_name' => 'سعود الغامدي', 'phone' => '0501112299'], 'received_at' => now()->subDays(3)]);
            LeadSourceEvent::create(['lead_id' => $lead->id, 'provider' => 'tiktok', 'form_name' => 'B', 'provider_lead_id' => 'r2', 'was_duplicate' => true, 'payload' => ['name' => 'Saud Alghamdi', 'mobile' => '+966 50 111 2299'], 'received_at' => now()->subDay()]);

            return $lead;
        });

        $rows = $this->actingAs($a['admin'])->getJson("/api/v1/leads/{$lead->uuid}/source-answers")->assertOk()->json('data.registrations');

        $this->assertCount(2, $rows);
        $this->assertSame('Saud Alghamdi', $rows[0]['written_as']['name']);
        $this->assertSame('+966 50 111 2299', $rows[0]['written_as']['phone']);
        $this->assertSame('0501112299', $rows[1]['written_as']['phone']);
        // The spellings are never merged into the lead's own name.
        $this->assertSame('سعود الغامدي', $this->asTenant($a['tenant'], fn () => $lead->fresh()->full_name));

        $this->actingAs($b['admin'])->getJson("/api/v1/leads/{$lead->uuid}/source-answers")->assertNotFound();
    }
}
